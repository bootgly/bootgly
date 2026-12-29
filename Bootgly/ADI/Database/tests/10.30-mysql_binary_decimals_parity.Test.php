<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Database;


use const INF;
use const LC_NUMERIC;
use const NAN;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function array_slice;
use function assert;
use function chr;
use function fclose;
use function fread;
use function fwrite;
use function intdiv;
use function is_nan;
use function is_string;
use function json_encode;
use function pack;
use function setlocale;
use function str_repeat;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function substr;
use ReflectionProperty;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Database\Connection;
use Bootgly\ADI\Databases\SQL\Config;
use Bootgly\ADI\Databases\SQL\Drivers\MySQL;
use Bootgly\ADI\Databases\SQL\Drivers\MySQL\Capabilities;
use Bootgly\ADI\Databases\SQL\Drivers\MySQL\Decoder;


$packet = static function (string $payload, int $sequence): string {
   return substr(pack('V', strlen($payload)), 0, 3) . chr($sequence) . $payload;
};
$lenenc = static fn (string $s): string => chr(strlen($s)) . $s;
$columnPacket = static function (string $name, int $type, int $decimals, int $flags = 0) use ($lenenc): string {
   return $lenenc('def')
      . $lenenc('db')
      . $lenenc('t')
      . $lenenc('t')
      . $lenenc($name)
      . $lenenc($name)
      . "\x0C"
      . pack('v', 33)      // charset utf8
      . pack('V', 12)      // column length
      . chr($type)
      . pack('v', $flags)
      . chr($decimals)
      . "\x00\x00";
};
$binaryRow = static function (int $count, string $values): string {
   $bitmap = str_repeat("\x00", intdiv($count + 9, 8));

   return "\x00{$bitmap}{$values}";
};
$clock = static function (int $sign, int $days, int $h, int $m, int $s, null|int $micro = null): string {
   $body = chr($sign) . pack('V', $days) . chr($h) . chr($m) . chr($s);
   if ($micro !== null) {
      $body .= pack('V', $micro);
   }

   return chr(strlen($body)) . $body;
};
$stamp = static function (int $y, int $mo, int $d, null|array $t = null, null|int $micro = null): string {
   $body = pack('v', $y) . chr($mo) . chr($d);
   if ($t !== null) {
      $body .= chr($t[0]) . chr($t[1]) . chr($t[2]);
   }
   if ($micro !== null) {
      $body .= pack('V', $micro);
   }

   return chr(strlen($body)) . $body;
};


return new Test(
   description: 'MySQL Decoder & Driver: binary FLOAT, TIME(fsp), zero DATE/DATETIME(fsp) match text protocol using column decimals',
   test: function () use ($packet, $columnPacket, $binaryRow, $clock, $stamp) {
      $Decoder = new Decoder;

      // # 1. describe() parses column decimals accurately
      $colPlain = $Decoder->read($columnPacket('a', Decoder::TYPE_FLOAT, 31), 'column');
      $colFixed = $Decoder->read($columnPacket('b', Decoder::TYPE_FLOAT, 3), 'column');
      $colTime = $Decoder->read($columnPacket('c', Decoder::TYPE_TIME, 3), 'column');
      yield assert(
         assertion: ($colPlain['decimals'] ?? null) === 31
            && ($colFixed['decimals'] ?? null) === 3
            && ($colTime['decimals'] ?? null) === 3,
         description: 'Column definition packet exposes decimals byte: ' . json_encode([$colPlain, $colFixed, $colTime])
      );

      // # 2. Binary FLOAT matches MySQL text protocol (plain %.6g and fixed %.Df) and keeps non-finite floats intact
      $floatCols = [
         ['type' => Decoder::TYPE_FLOAT, 'flags' => 0, 'decimals' => 31],
         ['type' => Decoder::TYPE_FLOAT, 'flags' => 0, 'decimals' => 31],
         ['type' => Decoder::TYPE_FLOAT, 'flags' => 0, 'decimals' => 31],
         ['type' => Decoder::TYPE_FLOAT, 'flags' => 0, 'decimals' => 3],
         ['type' => Decoder::TYPE_FLOAT, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_FLOAT, 'flags' => 0, 'decimals' => 31],
         ['type' => Decoder::TYPE_FLOAT, 'flags' => 0, 'decimals' => 31],
      ];
      $floatPayload = $binaryRow(
         7,
         pack('g', 0.1)
         . pack('g', 1234567.0)
         . pack('g', 0.1234567)
         . pack('g', 16777.217)
         . pack('g', 1234567.0)
         . pack('g', INF)
         . pack('g', NAN)
      );
      $floats = $Decoder->read($floatPayload, 'binary', $floatCols);
      yield assert(
         assertion: $floats[0] === 0.1
            && $floats[1] === 1234570.0
            && $floats[2] === 0.123457
            && $floats[3] === 16777.217
            && $floats[4] === 1234567.0
            && $floats[5] === INF
            && is_nan($floats[6]),
         description: 'Binary FLOAT decodes with MySQL precision rules (distinguishing decimals=0 vs decimals=31): ' . json_encode(array_slice($floats, 0, 5))
      );

      // # 2b. Binary FLOAT stays locale-independent under comma-decimal LC_NUMERIC locales
      $previousLocale = setlocale(LC_NUMERIC, '0');
      $commaLocale = setlocale(
         LC_NUMERIC,
         'pt_BR.UTF-8',
         'pt_BR.utf8',
         'de_DE.UTF-8',
         'de_DE.utf8',
         'fr_FR.UTF-8',
         'fr_FR.utf8'
      );
      if (is_string($commaLocale) === true) {
         try {
            $localeCols = [
               ['type' => Decoder::TYPE_FLOAT, 'flags' => 0, 'decimals' => 31],
               ['type' => Decoder::TYPE_FLOAT, 'flags' => 0, 'decimals' => 3],
               ['type' => Decoder::TYPE_FLOAT, 'flags' => 0, 'decimals' => 31],
               ['type' => Decoder::TYPE_FLOAT, 'flags' => 0, 'decimals' => 31],
            ];
            $localePayload = $binaryRow(
               4,
               pack('g', 0.1)
               . pack('g', 16777.217)
               . pack('g', 1.5e-10)
               . pack('g', 16777200.0)
            );
            $localeFloats = $Decoder->read($localePayload, 'binary', $localeCols);
            yield assert(
               assertion: $localeFloats === [0.1, 16777.217, 1.5e-10, 16777200.0],
               description: "Binary FLOAT stays intact under comma-decimal locale {$commaLocale}: " . json_encode($localeFloats)
            );
         }
         finally {
            if (is_string($previousLocale) === true) {
               setlocale(LC_NUMERIC, $previousLocale);
            }
         }
      }

      // # 3. Binary TIME respects column decimals at length 0, 8, and 12 (positive and negative)
      $timeCols = [
         ['type' => Decoder::TYPE_TIME, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_TIME, 'flags' => 0, 'decimals' => 3],
         ['type' => Decoder::TYPE_TIME, 'flags' => 0, 'decimals' => 3],
         ['type' => Decoder::TYPE_TIME, 'flags' => 0, 'decimals' => 3],
         ['type' => Decoder::TYPE_TIME, 'flags' => 0, 'decimals' => 3],
         ['type' => Decoder::TYPE_TIME, 'flags' => 0, 'decimals' => 6],
      ];
      $timePayload = $binaryRow(
         6,
         "\x00"
         . "\x00"
         . $clock(0, 0, 10, 11, 12)
         . $clock(0, 0, 10, 11, 12, 500000)
         . $clock(1, 0, 0, 0, 0, 500000)
         . $clock(1, 0, 12, 34, 56, 789)
      );
      $times = $Decoder->read($timePayload, 'binary', $timeCols);
      yield assert(
         assertion: $times === [
            '00:00:00',
            '00:00:00.000',
            '10:11:12.000',
            '10:11:12.500',
            '-00:00:00.500',
            '-12:34:56.000789',
         ],
         description: 'Binary TIME formats exact column fsp digits: ' . json_encode($times)
      );

      // # 4. Zero DATE / DATETIME(fsp) / TIMESTAMP(fsp) match MySQL text protocol
      $zeroCols = [
         ['type' => Decoder::TYPE_DATE, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATETIME, 'flags' => 0, 'decimals' => 0],
         ['type' => Decoder::TYPE_DATETIME, 'flags' => 0, 'decimals' => 3],
         ['type' => Decoder::TYPE_TIMESTAMP, 'flags' => 0, 'decimals' => 6],
         ['type' => Decoder::TYPE_DATETIME, 'flags' => 0, 'decimals' => 3],
      ];
      $zeroPayload = $binaryRow(
         5,
         "\x00"
         . "\x00"
         . "\x00"
         . "\x00"
         . $stamp(0, 0, 0, [1, 2, 3], 400000)
      );
      $zeros = $Decoder->read($zeroPayload, 'binary', $zeroCols);
      yield assert(
         assertion: $zeros === [
            '0000-00-00',
            '0000-00-00 00:00:00',
            '0000-00-00 00:00:00.000',
            '0000-00-00 00:00:00.000000',
            '0000-00-00 01:02:03.400',
         ],
         description: 'Binary zero DATE and DATETIME(fsp)/TIMESTAMP(fsp) match text format: ' . json_encode($zeros)
      );

      // # 5. End-to-end MySQL driver forwards decimals from column packet into $this->meta
      [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($client, false);
      stream_set_blocking($server, false);

      $Config = new Config(['driver' => 'mysql', 'secure' => ['mode' => 'disable']]);
      $Connection = new Connection($Config);
      $Connection->attach($client);
      $MySQL = new MySQL($Config, $Connection);
      // ! Enable DEPRECATE_EOF so column packets go straight to rows
      (new ReflectionProperty($MySQL, 'capabilities'))->setValue($MySQL, Capabilities::DEPRECATE_EOF);

      $Op = $MySQL->query('SELECT a, b, c, f, h FROM t WHERE id = ?', [1]);
      $MySQL->advance($Op);
      fread($server, 8192); // COM_STMT_PREPARE

      // @ Send PREPARE OK (stmt=1, cols=5, params=1) + 1 param def + 5 col defs
      $prepareOk = "\x00" . pack('V', 1) . pack('v', 5) . pack('v', 1) . "\x00" . pack('v', 0);
      fwrite(
         $server,
         $packet($prepareOk, 1)
         . $packet($columnPacket('?', Decoder::TYPE_LONG, 0), 2)
         . $packet($columnPacket('a', Decoder::TYPE_FLOAT, 31), 3)
         . $packet($columnPacket('b', Decoder::TYPE_FLOAT, 3), 4)
         . $packet($columnPacket('c', Decoder::TYPE_TIME, 3), 5)
         . $packet($columnPacket('f', Decoder::TYPE_DATE, 0), 6)
         . $packet($columnPacket('h', Decoder::TYPE_DATETIME, 3), 7)
      );
      $MySQL->advance($Op);
      fread($server, 8192); // COM_STMT_EXECUTE

      // @ Send result set: column count = 5, 5 column defs, 1 binary row, OK terminator
      $rowBytes = $binaryRow(
         5,
         pack('g', 0.1)
         . pack('g', 16777.217)
         . $clock(0, 0, 10, 11, 12, 500000)
         . "\x00"
         . "\x00"
      );
      fwrite(
         $server,
         $packet("\x05", 1)
         . $packet($columnPacket('a', Decoder::TYPE_FLOAT, 31), 2)
         . $packet($columnPacket('b', Decoder::TYPE_FLOAT, 3), 3)
         . $packet($columnPacket('c', Decoder::TYPE_TIME, 3), 4)
         . $packet($columnPacket('f', Decoder::TYPE_DATE, 0), 5)
         . $packet($columnPacket('h', Decoder::TYPE_DATETIME, 3), 6)
         . $packet($rowBytes, 7)
         . $packet("\xFE\x00\x00\x02\x00\x00\x00", 8)
      );
      $MySQL->advance($Op);

      $row = $Op->Result?->rows[0] ?? null;
      $Connection->disconnect();
      fclose($server);

      yield assert(
         assertion: $Op->finished === true
            && $Op->error === null
            && $row === [
               'a' => 0.1,
               'b' => 16777.217,
               'c' => '10:11:12.500',
               'f' => '0000-00-00',
               'h' => '0000-00-00 00:00:00.000',
            ],
         description: 'MySQL driver forwards decimals metadata from column packets into binary row decoding: ' . json_encode($row)
      );
   }
);
