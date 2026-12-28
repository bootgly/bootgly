<?php


use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL\Drivers\MySQL\Decoder;


// ! Binary row builder — 0x00 header + NULL bitmap (offset 2) + values
$row = static function (int $count, string $values): string {
   $bitmap = str_repeat("\x00", intdiv($count + 9, 8));

   return "\x00{$bitmap}{$values}";
};
// ! Binary temporal value: length byte + year/month/day [+ h/m/s [+ µs]]
$stamp = static function (int $year, int $month, int $day, null|array $time = null, null|int $micro = null): string {
   $value = pack('v', $year) . chr($month) . chr($day);

   if ($time !== null) {
      $value .= chr($time[0]) . chr($time[1]) . chr($time[2]);
   }

   if ($micro !== null) {
      $value .= pack('V', $micro);
   }

   return chr(strlen($value)) . $value;
};
$same = static function (mixed $Value, DateTimeImmutable $Expected): bool {
   $format = 'Y-m-d H:i:s.u P e U';

   return $Value instanceof DateTimeImmutable && $Value->format($format) === $Expected->format($format);
};


return new Test(
   description: 'MySQL: binary temporal values decode to the DateTimeImmutable the string form gives',
   test: function () use ($row, $stamp, $same) {
      $Decoder = new Decoder;
      $DATETIME = [['type' => Decoder::TYPE_DATETIME, 'flags' => 0]];
      $zone = date_default_timezone_get();

      try {
         date_default_timezone_set('UTC');

         // # Lengths 11, 7 and 4
         $fields = $Decoder->read($row(1, $stamp(2026, 7, 8, [10, 20, 30], 123456)), 'binary', $DATETIME);

         yield assert(
            assertion: $same($fields[0], new DateTimeImmutable('2026-07-08 10:20:30.123456')),
            description: 'An 11-byte DATETIME keeps its microseconds'
         );

         $fields = $Decoder->read($row(1, $stamp(2026, 7, 8, [10, 20, 30])), 'binary', $DATETIME);

         yield assert(
            assertion: $same($fields[0], new DateTimeImmutable('2026-07-08 10:20:30')),
            description: 'A 7-byte DATETIME has zero microseconds'
         );

         $fields = $Decoder->read(
            $row(1, $stamp(2026, 7, 8)),
            'binary',
            [['type' => Decoder::TYPE_DATE, 'flags' => 0]]
         );

         yield assert(
            assertion: $same($fields[0], new DateTimeImmutable('2026-07-08')),
            description: 'A 4-byte DATE is midnight'
         );

         // # Zero dates stay strings
         $fields = $Decoder->read($row(1, "\x00"), 'binary', $DATETIME);
         $time = $Decoder->read($row(1, $stamp(0, 0, 0, [10, 20, 30])), 'binary', $DATETIME);
         $date = $Decoder->read($row(1, $stamp(0, 0, 0)), 'binary', $DATETIME);
         $micro = $Decoder->read($row(1, $stamp(0, 0, 0, [1, 2, 3], 4)), 'binary', $DATETIME);

         yield assert(
            assertion: $fields[0] === '0000-00-00 00:00:00'
               && $time[0] === '0000-00-00 10:20:30'
               && $date[0] === '0000-00-00'
               && $micro[0] === '0000-00-00 01:02:03.000004',
            description: 'Zero dates, with or without a time part, stay strings'
         );

         // # Day overflow normalizes like the constructor; partial-zero dates stay strings
         $overflow = $Decoder->read($row(1, $stamp(2026, 2, 30)), 'binary', $DATETIME);
         $month = $Decoder->read($row(1, $stamp(2026, 0, 15)), 'binary', $DATETIME);
         $day = $Decoder->read($row(1, $stamp(1980, 5, 0)), 'binary', $DATETIME);
         $year = $Decoder->read($row(1, $stamp(0, 5, 10)), 'binary', $DATETIME);

         yield assert(
            assertion: $same($overflow[0], new DateTimeImmutable('2026-02-30'))
               && $month[0] === '2026-00-15'
               && $day[0] === '1980-05-00'
               && $year[0] === '0000-05-10',
            description: 'Day overflow normalizes like new DateTimeImmutable(); partial-zero year/month/day stay strings'
         );

         // # The default timezone in force at decode time applies
         date_default_timezone_set('America/New_York');
         $gap = $Decoder->read($row(1, $stamp(2026, 3, 8, [2, 30, 0])), 'binary', $DATETIME);
         $overlap = $Decoder->read($row(1, $stamp(2026, 11, 1, [1, 30, 0])), 'binary', $DATETIME);

         yield assert(
            assertion: $same($gap[0], new DateTimeImmutable('2026-03-08 02:30:00'))
               && $same($overlap[0], new DateTimeImmutable('2026-11-01 01:30:00'))
               && $gap[0]->getTimezone()->getName() === 'America/New_York',
            description: 'A timezone change is honored, DST gap and overlap included'
         );

         // # East of UTC: the repeated hour keeps the constructor's offset
         date_default_timezone_set('Europe/London');
         $overlap = $Decoder->read($row(1, $stamp(2026, 10, 25, [1, 30, 0])), 'binary', $DATETIME);
         $gap = $Decoder->read($row(1, $stamp(2026, 3, 29, [1, 30, 0])), 'binary', $DATETIME);
         $summer = $Decoder->read($row(1, $stamp(2026, 7, 8, [10, 20, 30])), 'binary', $DATETIME);

         yield assert(
            assertion: $same($overlap[0], new DateTimeImmutable('2026-10-25 01:30:00'))
               && $same($gap[0], new DateTimeImmutable('2026-03-29 01:30:00'))
               && $same($summer[0], new DateTimeImmutable('2026-07-08 10:20:30')),
            description: 'London DST overlap, gap and summer time match the constructor'
         );

         date_default_timezone_set('Asia/Kolkata');
         $fields = $Decoder->read($row(1, $stamp(2026, 7, 8, [10, 20, 30])), 'binary', $DATETIME);

         yield assert(
            assertion: $same($fields[0], new DateTimeImmutable('2026-07-08 10:20:30'))
               && $fields[0]->getTimezone()->getName() === 'Asia/Kolkata',
            description: 'Each later change applies the new timezone'
         );

         // # Transition days are kept per year: a second year of the same zone has its own
         date_default_timezone_set('Europe/London');
         $first = $Decoder->read($row(1, $stamp(2026, 7, 8, [10, 20, 0])), 'binary', $DATETIME);
         $second = $Decoder->read($row(1, $stamp(2025, 10, 26, [1, 30, 0])), 'binary', $DATETIME);

         yield assert(
            assertion: $same($first[0], new DateTimeImmutable('2026-07-08 10:20:00'))
               && $same($second[0], new DateTimeImmutable('2025-10-26 01:30:00')),
            description: 'A second year read in the same timezone keeps its own DST overlap'
         );

         // # Out-of-range parts and years leave the fast path
         date_default_timezone_set('UTC');
         $hour = $Decoder->read($row(1, $stamp(2026, 7, 8, [25, 0, 0])), 'binary', $DATETIME);
         $micro = $Decoder->read($row(1, $stamp(2026, 7, 8, [10, 20, 30], 1000000)), 'binary', $DATETIME);
         $day = $Decoder->read($row(1, $stamp(2026, 7, 32)), 'binary', $DATETIME);

         yield assert(
            assertion: $hour[0] === '2026-07-08 25:00:00'
               && $same($micro[0], new DateTimeImmutable('2026-07-08 10:20:30.1000000'))
               && $day[0] === '2026-07-32',
            description: 'An invalid hour or day stays a string; 7-digit microseconds parse like the constructor'
         );

         date_default_timezone_set('Europe/London');
         $late = $Decoder->read($row(1, $stamp(2100, 10, 31, [1, 30, 0])), 'binary', $DATETIME);
         $Late = new DateTimeImmutable('2100-10-31 01:30:00');
         date_default_timezone_set('America/Goose_Bay');
         $midnight = $Decoder->read($row(1, $stamp(1987, 10, 25, [0, 0, 0])), 'binary', $DATETIME);

         yield assert(
            assertion: $same($late[0], $Late)
               && $same($midnight[0], new DateTimeImmutable('1987-10-25 00:00:00')),
            description: 'A year past 2099 and a historical midnight transition match the constructor'
         );

         // # The cursor advances past every temporal length
         $fields = $Decoder->read(
            $row(4, $stamp(2026, 1, 2, [3, 4, 5], 6) . $stamp(2026, 1, 2) . "\x00" . "\x02ok"),
            'binary',
            [
               ['type' => Decoder::TYPE_TIMESTAMP, 'flags' => 0],
               ['type' => Decoder::TYPE_DATE, 'flags' => 0],
               ['type' => Decoder::TYPE_DATETIME, 'flags' => 0],
               ['type' => Decoder::TYPE_VAR_STRING, 'flags' => 0],
            ]
         );

         yield assert(
            assertion: count($fields) === 4
               && $same($fields[0], new DateTimeImmutable('2026-01-02 03:04:05.000006'))
               && $same($fields[1], new DateTimeImmutable('2026-01-02'))
               && $fields[2] === '0000-00-00 00:00:00'
               && $fields[3] === 'ok',
            description: 'Mixed temporal lengths leave the cursor on the next column'
         );
      }
      finally {
         date_default_timezone_set($zone);
      }
   }
);
