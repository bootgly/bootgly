<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Tests\MySQLPartialZeroDates;


use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function assert;
use function chr;
use function fclose;
use function fread;
use function fwrite;
use function intdiv;
use function pack;
use function str_repeat;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use DateTimeImmutable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Database\Connection;
use Bootgly\ADI\Databases\SQL\Config;
use Bootgly\ADI\Databases\SQL\Drivers\MySQL;
use Bootgly\ADI\Databases\SQL\Drivers\MySQL\Decoder;


$column = static function (string $name, int $type, int $decimals = 0, int $flags = 0): string {
   return "\x03def\x02db\x01t\x01t"
      . chr(strlen($name)) . $name
      . chr(strlen($name)) . $name
      . "\x0C" . pack('v', 45) . pack('V', 255) . chr($type) . pack('v', $flags) . chr($decimals) . "\x00\x00";
};
$textRow = static function (null|string ...$cells): string {
   $payload = '';
   foreach ($cells as $cell) {
      $payload .= $cell === null ? "\xFB" : chr(strlen($cell)) . $cell;
   }

   return $payload;
};
$binaryRow = static function (int $count, string $values): string {
   $bitmap = str_repeat("\x00", intdiv($count + 9, 8));

   return "\x00{$bitmap}{$values}";
};
$stamp = static function (int $year, int $month, int $day, null|array $time = null, null|int $micro = null): string {
   $body = pack('v', $year) . chr($month) . chr($day);
   if ($time !== null) {
      $body .= chr($time[0]) . chr($time[1]) . chr($time[2]);
   }
   if ($micro !== null) {
      $body .= pack('V', $micro);
   }

   return chr(strlen($body)) . $body;
};


return new Test(
   description: 'MySQL: zero, partial-zero and impossible calendar dates (MY-32) stay raw strings identically across text and binary protocols while valid dates decode to DateTimeImmutable',
   test: function () use ($column, $textRow, $binaryRow, $stamp) {
      // # 1. Binary protocol (Decoder::read): DATE, DATETIME, DATETIME(fsp), TIMESTAMP
      $Decoder = new Decoder;

      $binaryMeta = [
         ['type' => Decoder::TYPE_DATE, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATE, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATE, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATE, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATE, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATETIME, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATETIME, 'flags' => 0, 'decimals' => 6],
         ['type' => Decoder::TYPE_DATETIME, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATETIME, 'flags' => 0, 'decimals' => 6],
         ['type' => Decoder::TYPE_DATETIME, 'flags' => 0, 'decimals' => 6],
         ['type' => Decoder::TYPE_TIMESTAMP, 'flags' => 0, 'decimals' => 3],
         ['type' => Decoder::TYPE_DATE, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATE, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATE, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATE, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATETIME, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATETIME, 'flags' => 0, 'decimals' => 6],
         ['type' => Decoder::TYPE_TIMESTAMP, 'flags' => 0, 'decimals' => 3],
         ['type' => Decoder::TYPE_DATE, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATE, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATE, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATE, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATE, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATE, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATETIME, 'flags' => 0, 'decimals' => 6],
      ];

      $binaryValues = $Decoder->read(
         $binaryRow(
            25,
            "\x00"
            . $stamp(1980, 0, 0)
            . $stamp(1980, 5, 0)
            . $stamp(0, 5, 10)
            . $stamp(2026, 0, 15)
            . $stamp(1980, 0, 0, [12, 34, 56])
            . $stamp(1980, 5, 0, [0, 0, 0], 123456)
            . $stamp(1980, 5, 0) // 4-byte midnight DATETIME wire encoding
            . $stamp(1980, 5, 0) // 4-byte midnight DATETIME(6) wire encoding
            . $stamp(0, 5, 10, [1, 2, 3], 456789)
            . $stamp(1980, 5, 0, [4, 5, 6], 789000)
            . $stamp(2021, 2, 31)
            . $stamp(2021, 4, 31)
            . $stamp(2021, 2, 29)
            . $stamp(1900, 2, 29)
            . $stamp(2021, 2, 31, [12, 34, 56])
            . $stamp(2021, 4, 31, [1, 2, 3], 456789)
            . $stamp(2021, 6, 31, [4, 5, 6], 789000)
            . $stamp(1980, 5, 15)
            . $stamp(2024, 2, 29)
            . $stamp(2000, 2, 29)
            . $stamp(2021, 4, 30)
            . $stamp(1, 1, 1)
            . $stamp(9999, 12, 31)
            . $stamp(2026, 12, 28, [10, 20, 30], 654321)
         ),
         'binary',
         $binaryMeta
      );

      yield assert(
         assertion: $binaryValues[0] === '0000-00-00'
            && $binaryValues[1] === '1980-00-00'
            && $binaryValues[2] === '1980-05-00'
            && $binaryValues[3] === '0000-05-10'
            && $binaryValues[4] === '2026-00-15'
            && $binaryValues[5] === '1980-00-00 12:34:56'
            && $binaryValues[6] === '1980-05-00 00:00:00.123456'
            && $binaryValues[7] === '1980-05-00 00:00:00'
            && $binaryValues[8] === '1980-05-00 00:00:00.000000'
            && $binaryValues[9] === '0000-05-10 01:02:03.456789'
            && $binaryValues[10] === '1980-05-00 04:05:06.789'
            && $binaryValues[11] === '2021-02-31'
            && $binaryValues[12] === '2021-04-31'
            && $binaryValues[13] === '2021-02-29'
            && $binaryValues[14] === '1900-02-29'
            && $binaryValues[15] === '2021-02-31 12:34:56'
            && $binaryValues[16] === '2021-04-31 01:02:03.456789'
            && $binaryValues[17] === '2021-06-31 04:05:06.789',
         description: 'Binary protocol returns all zero, partial-zero and impossible calendar DATE/DATETIME/TIMESTAMP values as exact wire strings'
      );

      yield assert(
         assertion: $binaryValues[18] instanceof DateTimeImmutable
            && $binaryValues[18]->format('Y-m-d') === '1980-05-15'
            && $binaryValues[19] instanceof DateTimeImmutable
            && $binaryValues[19]->format('Y-m-d') === '2024-02-29'
            && $binaryValues[20] instanceof DateTimeImmutable
            && $binaryValues[20]->format('Y-m-d') === '2000-02-29'
            && $binaryValues[21] instanceof DateTimeImmutable
            && $binaryValues[21]->format('Y-m-d') === '2021-04-30'
            && $binaryValues[22] instanceof DateTimeImmutable
            && $binaryValues[22]->format('Y-m-d') === '0001-01-01'
            && $binaryValues[23] instanceof DateTimeImmutable
            && $binaryValues[23]->format('Y-m-d') === '9999-12-31'
            && $binaryValues[24] instanceof DateTimeImmutable
            && $binaryValues[24]->format('Y-m-d H:i:s.u') === '2026-12-28 10:20:30.654321',
         description: 'Binary protocol still decodes valid dates, leap years, year 0001/9999 and microsecond datetimes as DateTimeImmutable'
      );

      // # 2. Text protocol (Drivers\MySQL::parse) over Unix socket pair — exact parity with binary
      [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($client, false);
      stream_set_blocking($server, false);

      $Config = new Config(['driver' => 'mysql', 'secure' => ['mode' => 'disable']]);
      $Connection = new Connection($Config);
      $Connection->attach($client);
      $MySQL = new MySQL($Config, $Connection);

      try {
         $Operation = $MySQL->query('SELECT * FROM partial_zero_dates');
         $MySQL->advance($Operation);
         fread($server, 8192);

         $eof = "\xFE" . pack('v', 0) . pack('v', 0);
         $cols = [
            ['d0', Decoder::TYPE_DATE, 0],
            ['d1', Decoder::TYPE_DATE, 0],
            ['d2', Decoder::TYPE_DATE, 0],
            ['d3', Decoder::TYPE_DATE, 0],
            ['d4', Decoder::TYPE_DATE, 0],
            ['dt1', Decoder::TYPE_DATETIME, 0],
            ['dt2', Decoder::TYPE_DATETIME, 6],
            ['dt3', Decoder::TYPE_DATETIME, 0],
            ['dt4', Decoder::TYPE_DATETIME, 6],
            ['dt5', Decoder::TYPE_DATETIME, 6],
            ['ts1', Decoder::TYPE_TIMESTAMP, 3],
            ['inv1', Decoder::TYPE_DATE, 0],
            ['inv2', Decoder::TYPE_DATE, 0],
            ['inv3', Decoder::TYPE_DATE, 0],
            ['inv4', Decoder::TYPE_DATE, 0],
            ['inv5', Decoder::TYPE_DATETIME, 0],
            ['inv6', Decoder::TYPE_DATETIME, 6],
            ['inv7', Decoder::TYPE_TIMESTAMP, 3],
            ['ok1', Decoder::TYPE_DATE, 0],
            ['ok2', Decoder::TYPE_DATE, 0],
            ['ok2b', Decoder::TYPE_DATE, 0],
            ['ok2c', Decoder::TYPE_DATE, 0],
            ['ok3', Decoder::TYPE_DATE, 0],
            ['ok3b', Decoder::TYPE_DATE, 0],
            ['ok4', Decoder::TYPE_DATETIME, 6],
         ];

         $seq = 1;
         fwrite($server, $MySQL->Encoder->frame(chr(25), $seq++));
         foreach ($cols as [$name, $type, $decimals]) {
            fwrite($server, $MySQL->Encoder->frame($column($name, $type, $decimals), $seq++));
         }
         fwrite($server, $MySQL->Encoder->frame($eof, $seq++));
         fwrite($server, $MySQL->Encoder->frame(
            $textRow(
               '0000-00-00',
               '1980-00-00',
               '1980-05-00',
               '0000-05-10',
               '2026-00-15',
               '1980-00-00 12:34:56',
               '1980-05-00 00:00:00.123456',
               '1980-05-00 00:00:00',
               '1980-05-00 00:00:00.000000',
               '0000-05-10 01:02:03.456789',
               '1980-05-00 04:05:06.789',
               '2021-02-31',
               '2021-04-31',
               '2021-02-29',
               '1900-02-29',
               '2021-02-31 12:34:56',
               '2021-04-31 01:02:03.456789',
               '2021-06-31 04:05:06.789',
               '1980-05-15',
               '2024-02-29',
               '2000-02-29',
               '2021-04-30',
               '0001-01-01',
               '9999-12-31',
               '2026-12-28 10:20:30.654321'
            ),
            $seq++
         ));
         fwrite($server, $MySQL->Encoder->frame($eof, $seq));
         $MySQL->advance($Operation);

         $row = $Operation->Result?->row ?? [];

         yield assert(
            assertion: $Operation->finished === true
               && $Operation->error === null
               && $row['d0'] === '0000-00-00'
               && $row['d1'] === '1980-00-00'
               && $row['d2'] === '1980-05-00'
               && $row['d3'] === '0000-05-10'
               && $row['d4'] === '2026-00-15'
               && $row['dt1'] === '1980-00-00 12:34:56'
               && $row['dt2'] === '1980-05-00 00:00:00.123456'
               && $row['dt3'] === '1980-05-00 00:00:00'
               && $row['dt4'] === '1980-05-00 00:00:00.000000'
               && $row['dt5'] === '0000-05-10 01:02:03.456789'
               && $row['ts1'] === '1980-05-00 04:05:06.789'
               && $row['inv1'] === '2021-02-31'
               && $row['inv2'] === '2021-04-31'
               && $row['inv3'] === '2021-02-29'
               && $row['inv4'] === '1900-02-29'
               && $row['inv5'] === '2021-02-31 12:34:56'
               && $row['inv6'] === '2021-04-31 01:02:03.456789'
               && $row['inv7'] === '2021-06-31 04:05:06.789',
            description: 'Text protocol returns all zero, partial-zero and impossible calendar DATE/DATETIME/TIMESTAMP values as exact wire strings'
         );

         yield assert(
            assertion: $row['ok1'] instanceof DateTimeImmutable
               && $row['ok1']->format('Y-m-d') === '1980-05-15'
               && $row['ok2'] instanceof DateTimeImmutable
               && $row['ok2']->format('Y-m-d') === '2024-02-29'
               && $row['ok2b'] instanceof DateTimeImmutable
               && $row['ok2b']->format('Y-m-d') === '2000-02-29'
               && $row['ok2c'] instanceof DateTimeImmutable
               && $row['ok2c']->format('Y-m-d') === '2021-04-30'
               && $row['ok3'] instanceof DateTimeImmutable
               && $row['ok3']->format('Y-m-d') === '0001-01-01'
               && $row['ok3b'] instanceof DateTimeImmutable
               && $row['ok3b']->format('Y-m-d') === '9999-12-31'
               && $row['ok4'] instanceof DateTimeImmutable
               && $row['ok4']->format('Y-m-d H:i:s.u') === '2026-12-28 10:20:30.654321',
            description: 'Text protocol decodes valid dates, leap years, year 0001/9999 and microsecond datetimes identically to binary protocol'
         );
      }
      finally {
         fclose($server);
         $Connection->disconnect();
      }
   }
);
