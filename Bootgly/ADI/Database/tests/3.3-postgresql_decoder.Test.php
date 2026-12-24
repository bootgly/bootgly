<?php


use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL\Drivers\PostgreSQL\Decoder;
use Bootgly\ADI\Databases\SQL\Drivers\PostgreSQL\Message;


return new Test(
   description: 'Database: PostgreSQL decoder reads fragmented backend messages',
   test: function () {
      $Decoder = new Decoder;

      $readyLength = pack('N', 5);
      $ready = "Z{$readyLength}I";

      yield assert(
         assertion: $Decoder->decode(substr($ready, 0, 3)) === [],
         description: 'Decoder keeps incomplete message buffered'
      );

      $Messages = $Decoder->decode(substr($ready, 3));
      $Message = $Messages[0] ?? null;

      yield assert(
         assertion: $Message instanceof Message && $Message->type === 'Z' && $Message->fields['status'] === 'I',
         description: 'Decoder emits ReadyForQuery after remaining bytes arrive'
      );

      $errorPayload = "SFEHLER\0VERROR\0Mboom\0\0";
      $errorLength = pack('N', strlen($errorPayload) + 4);
      $error = "E{$errorLength}{$errorPayload}";
      $Messages = $Decoder->decode($error);
      $Message = $Messages[0] ?? null;

      yield assert(
         assertion: $Message instanceof Message
            && $Message->fields['severity'] === 'ERROR'
            && $Message->fields['severity_localized'] === 'FEHLER'
            && $Message->fields['message'] === 'boom',
         description: 'Decoder maps ErrorResponse fields, the severity never translated apart from the localized one'
      );

      $columnCount = pack('n', 1);
      $columnTable = pack('N', 0);
      $columnAttribute = pack('n', 0);
      $columnType = pack('N', 23);
      $columnSize = pack('n', 4);
      $columnModifier = pack('N', 0xFFFFFFFF);
      $columnFormat = pack('n', 0);
      $columnPayload = "{$columnCount}value\0{$columnTable}{$columnAttribute}{$columnType}{$columnSize}{$columnModifier}{$columnFormat}";
      $columnLength = pack('N', strlen($columnPayload) + 4);
      $rowCount = pack('n', 1);
      $rowValueLength = pack('N', 2);
      $rowPayload = "{$rowCount}{$rowValueLength}42";
      $rowLength = pack('N', strlen($rowPayload) + 4);
      $batch = "T{$columnLength}{$columnPayload}D{$rowLength}{$rowPayload}";
      $Messages = $Decoder->decode($batch);

      yield assert(
         assertion: count($Messages) === 2,
         description: 'Decoder emits batched RowDescription and DataRow messages'
      );

      yield assert(
         assertion: ($Messages[0]->fields['columns'][0]['name'] ?? null) === 'value',
         description: 'Decoder reads RowDescription column metadata'
      );

      yield assert(
         assertion: ($Messages[1]->fields['values'][0] ?? null) === '42',
         description: 'Decoder reads DataRow values'
      );

      $keyPayload = pack('N', 123) . pack('N', 456);
      $keyLength = pack('N', strlen($keyPayload) + 4);
      $statusPayload = "server_version\0" . "16.4\0";
      $statusLength = pack('N', strlen($statusPayload) + 4);
      $noticePayload = "SNOTICE\0Mhello\0\0";
      $noticeLength = pack('N', strlen($noticePayload) + 4);
      $notificationPayload = pack('N', 789) . "events\0payload\0";
      $notificationLength = pack('N', strlen($notificationPayload) + 4);
      $Messages = $Decoder->decode("K{$keyLength}{$keyPayload}S{$statusLength}{$statusPayload}N{$noticeLength}{$noticePayload}A{$notificationLength}{$notificationPayload}");

      yield assert(
         assertion: ($Messages[0]->fields['process'] ?? null) === 123
            && ($Messages[0]->fields['secret'] ?? null) === 456,
         description: 'Decoder reads BackendKeyData'
      );

      yield assert(
         assertion: ($Messages[1]->fields['name'] ?? null) === 'server_version'
            && ($Messages[1]->fields['value'] ?? null) === '16.4',
         description: 'Decoder reads ParameterStatus'
      );

      yield assert(
         assertion: ($Messages[2]->fields['notice']['message'] ?? null) === 'hello'
            && ($Messages[3]->fields['channel'] ?? null) === 'events'
            && ($Messages[3]->fields['payload'] ?? null) === 'payload',
         description: 'Decoder reads NoticeResponse and NotificationResponse'
      );

      // @ Streaming feed()/pull()/cast() contract: NULL cells, scalar casts, no-op
      //   tag skipping (2/s/3), discard mode, split frames, and malformed lengths
      $Stream = new Decoder;
      $nullLen = pack('N', 0xFFFFFFFF);
      $row1Payload = pack('n', 6)
         . $nullLen
         . $nullLen
         . pack('N', 2) . '42'
         . pack('N', 1) . 't'
         . pack('N', 3) . '3.5'
         . pack('N', 6) . '\x6869';
      $row1 = 'D' . pack('N', strlen($row1Payload) + 4) . $row1Payload;
      $bindComplete = '2' . pack('N', 4);
      $portalSuspended = 's' . pack('N', 4);
      $closeComplete = '3' . pack('N', 4);
      $cmdTag = "SELECT 1\0";
      $cmdComplete = 'C' . pack('N', strlen($cmdTag) + 4) . $cmdTag;
      $readyMsg = 'Z' . pack('N', 5) . 'I';

      $cols = ['null_int', 'null_text', 'num', 'flag', 'ratio', 'bin'];
      $types = [23, 25, 23, 16, 701, 17];
      $rows = [];

      // Split the DataRow mid-frame across two feed() calls
      $wire = "{$bindComplete}{$portalSuspended}{$closeComplete}{$row1}{$cmdComplete}{$readyMsg}";
      $split = strlen($bindComplete . $portalSuspended . $closeComplete) + 10;
      $Stream->feed(substr($wire, 0, $split));

      yield assert(
         assertion: $Stream->pull($rows, $cols, $types) === null && $rows === [],
         description: 'Decoder::pull() returns null and buffers partial DataRow across split feeds'
      );

      $Stream->feed(substr($wire, $split));
      $Complete = $Stream->pull($rows, $cols, $types);
      $Ready = $Stream->pull($rows, $cols, $types);

      yield assert(
         assertion: $Complete instanceof Message && $Complete->type === 'C'
            && $Ready instanceof Message && $Ready->type === 'Z'
            && count($rows) === 1
            && $rows[0]['null_int'] === null
            && $rows[0]['null_text'] === null
            && $rows[0]['num'] === 42
            && $rows[0]['flag'] === true
            && $rows[0]['ratio'] === 3.5
            && $rows[0]['bin'] === 'hi',
         description: 'Decoder::pull() skips 2/s/3, preserves NULL cells, and casts scalars + bytea'
      );

      // Discard mode drains DataRows without appending to $rows
      $discarded = [];
      $Stream->feed("{$row1}{$cmdComplete}");
      $DiscardedComplete = $Stream->pull($discarded, $cols, $types, discard: true);

      yield assert(
         assertion: $DiscardedComplete instanceof Message && $DiscardedComplete->type === 'C'
            && $discarded === [],
         description: 'Decoder::pull(discard: true) drains DataRow frames without storing rows'
      );

      // Cold-path bytea escape, temporal DateTimeImmutable, and invalid temporal fallback via pull()
      $coldPayload = pack('n', 4)
         . pack('N', 6) . 'hi\041'
         . pack('N', 10) . '2026-01-02'
         . pack('N', 9) . 'not-a-dt!'
         . pack('N', 5) . 'plain';
      $coldRow = 'D' . pack('N', strlen($coldPayload) + 4) . $coldPayload;
      $coldRows = [];
      $Stream->feed("{$coldRow}{$cmdComplete}");
      $ColdComplete = $Stream->pull($coldRows, ['esc', 'dt', 'bad_dt', 'txt'], [17, 1082, 1082, 25]);

      yield assert(
         assertion: $ColdComplete instanceof Message && $ColdComplete->type === 'C'
            && count($coldRows) === 1
            && $coldRows[0]['esc'] === 'hi!'
            && $coldRows[0]['dt'] instanceof DateTimeImmutable
            && $coldRows[0]['bad_dt'] === 'not-a-dt!'
            && $coldRows[0]['txt'] === 'plain',
         description: 'Decoder::pull() converts bytea escape, temporal OIDs, and preserves fallback strings'
      );

      // Malformed frame length (< 4) throws and resets buffer
      $badLengthThrown = false;
      $Stream->feed('D' . pack('N', 3));
      try {
         $Stream->pull($rows, $cols, $types);
      }
      catch (InvalidArgumentException) {
         $badLengthThrown = true;
      }
      $Stream->feed($readyMsg);
      $Recovered = $Stream->pull($rows, $cols, $types);

      yield assert(
         assertion: $badLengthThrown === true && $Recovered instanceof Message && $Recovered->type === 'Z',
         description: 'Decoder::pull() rejects declared lengths < 4 and resets its buffer'
      );
   }
);
