<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Drivers\PostgreSQL;


use function count;
use function hex2bin;
use function ord;
use function str_contains;
use function str_starts_with;
use function stripcslashes;
use function strlen;
use function strpos;
use function substr;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

use Bootgly\ADI\Databases\SQL\Drivers\PostgreSQL\Message;


/**
 * Incremental PostgreSQL backend message decoder.
 */
class Decoder
{
   private const array ERRORS = [
      'S' => 'severity_localized',
      'V' => 'severity',
      'C' => 'code',
      'M' => 'message',
      'D' => 'detail',
      'H' => 'hint',
      'P' => 'position',
      'W' => 'where',
      'F' => 'file',
      'L' => 'line',
      'R' => 'routine',
   ];

   // * Config
   // ...

   // * Data
   public string $buffer = '';

   // * Metadata
   private int $offset = 0;

   /** Reclaim consumed buffer head when offset exceeds this threshold. */
   private const int COMPACT_THRESHOLD = 16384;


   /**
    * Decode backend messages from an incremental byte stream.
    *
    * Uses an offset cursor instead of slicing the buffer on every consumed
    * message. The substr(buffer, total) call previously allocated a new
    * string per message — replaced with offset arithmetic that only
    * compacts the head when the consumed prefix is large.
    *
    * @return array<int,Message>
    */
   public function decode (string $bytes): array
   {
      if ($bytes !== '') {
         if ($this->buffer === '') {
            $this->buffer = $bytes;
            $this->offset = 0;
         }
         else {
            $this->buffer .= $bytes;
         }
      }

      $buffer = $this->buffer;
      $offset = $this->offset;
      $size = strlen($buffer);
      $Messages = [];

      while ($size - $offset >= 5) {
         $type = $buffer[$offset];
         // @ Inline 32-bit unsigned big-endian read — avoids unpack() syscall.
         $length = (ord($buffer[$offset + 1]) << 24)
                 | (ord($buffer[$offset + 2]) << 16)
                 | (ord($buffer[$offset + 3]) << 8)
                 | ord($buffer[$offset + 4]);

         if ($length < 4) {
            throw new InvalidArgumentException('PostgreSQL message length is invalid.');
         }

         $total = $length + 1;

         if ($size - $offset < $total) {
            break;
         }

         $base = $offset + 5;
         $offset += $total;

         // @@ Hot backend types decode straight from the shared buffer —
         //    no payload substr, no parse()/read() frames, integers inlined.
         //    The driver only consumes Message->fields, so hot messages skip
         //    retaining the payload string entirely.
         $Messages[] = match ($type) {
            'D' => new Message($type, '', [
               'values' => $this->fetch($buffer, $base, $base + $length - 4),
            ]),
            'Z' => new Message($type, '', [
               'status' => $buffer[$base] ?? '',
            ]),
            'C' => new Message($type, '', [
               'command' => substr($buffer, $base, $length - 5),
            ]),
            'T' => new Message($type, '', [
               'columns' => $this->describe($buffer, $base, $base + $length - 4),
            ]),
            '1' => new Message($type, '', [
               'status' => 'parse',
            ]),
            '2' => new Message($type, '', [
               'status' => 'bind',
            ]),
            default => $this->parse($type, substr($buffer, $base, $length - 4)),
         };
      }

      // @ Reclaim consumed buffer immediately when drained, else when head grows large.
      if ($offset === $size) {
         $this->buffer = '';
         $this->offset = 0;
      }
      elseif ($offset >= self::COMPACT_THRESHOLD) {
         $this->buffer = substr($buffer, $offset);
         $this->offset = 0;
      }
      else {
         $this->offset = $offset;
      }

      return $Messages;
   }

   /**
    * Append raw bytes to the incremental decode buffer.
    */
   public function feed (string $bytes): void
   {
      // ?
      if ($bytes === '') {
         return;
      }

      // @ Avoid copying when starting from an empty buffer.
      if ($this->buffer === '') {
         $this->buffer = $bytes;
         $this->offset = 0;

         return;
      }

      $this->buffer .= $bytes;
   }

   /**
    * Pull the next non-row backend message from the buffer, streaming any
    * preceding DataRow (`D`) messages directly into `$rows` (or discarding them
    * when `$discard` is `true`) and skipping extended-query no-ops (`2`, `s`, `3`).
    *
    * Avoids allocating per-row `Message`, wrapper array and intermediate field
    * array on the hot result-set path.
    *
    * @param array<int,array<string,mixed>> $rows
    * @param array<int,string> $columns
    * @param array<int,int> $types
    */
   public function pull (array &$rows, array $columns = [], array $types = [], bool $discard = false): null|Message
   {
      $buffer = $this->buffer;
      $offset = $this->offset;
      $size = strlen($buffer);
      $columnCount = count($columns);
      $Message = null;

      // @@
      while ($size - $offset >= 5) {
         $type = $buffer[$offset];
         $length = (ord($buffer[$offset + 1]) << 24)
                 | (ord($buffer[$offset + 2]) << 16)
                 | (ord($buffer[$offset + 3]) << 8)
                 | ord($buffer[$offset + 4]);

         if ($length < 4) {
            $this->buffer = '';
            $this->offset = 0;

            throw new InvalidArgumentException('PostgreSQL message length is invalid.');
         }

         $total = $length + 1;

         if ($size - $offset < $total) {
            break;
         }

         $base = $offset + 5;
         $offset += $total;

         // @ Hot path: stream DataRow straight into `$rows` with inline scalar casts.
         if ($type === 'D') {
            if ($discard) {
               continue;
            }

            $end = $base + $length - 4;

            if ($base + 2 > $end) {
               $rows[] = [];

               continue;
            }

            $count = (ord($buffer[$base]) << 8) | ord($buffer[$base + 1]);
            $cursor = $base + 2;
            $row = [];

            for ($index = 0; $index < $count; $index++) {
               if ($cursor + 4 > $end) {
                  break;
               }

               $fieldLength = (ord($buffer[$cursor]) << 24)
                            | (ord($buffer[$cursor + 1]) << 16)
                            | (ord($buffer[$cursor + 2]) << 8)
                            | ord($buffer[$cursor + 3]);
               $cursor += 4;

               $key = $index < $columnCount ? $columns[$index] : (string) $index;

               if ($fieldLength === 0xFFFFFFFF) {
                  $row[$key] = null;

                  continue;
               }

               if ($cursor + $fieldLength > $end) {
                  break;
               }

               $value = substr($buffer, $cursor, $fieldLength);
               $cursor += $fieldLength;
               $oid = $index < $columnCount ? $types[$index] : 0;

               $row[$key] = match ($oid) {
                  25, 1043, 1042, 114, 3802, 1700, 0 => $value,
                  20, 21, 23 => (int) $value,
                  700, 701 => (float) $value,
                  16 => $value === 't' || $value === 'true' || $value === '1',
                  17, 1082, 1083, 1114, 1184, 1266 => self::cast($value, $oid),
                  default => $value,
               };
            }

            $rows[] = $row;

            continue;
         }

         // @ Extended query no-ops — BindComplete / PortalSuspended / CloseComplete.
         if ($type === '2' || $type === 's' || $type === '3') {
            continue;
         }

         $Message = match ($type) {
            'Z' => new Message($type, '', [
               'status' => $buffer[$base] ?? '',
            ]),
            'C' => new Message($type, '', [
               'command' => substr($buffer, $base, $length - 5),
            ]),
            'T' => new Message($type, '', [
               'columns' => $this->describe($buffer, $base, $base + $length - 4),
            ]),
            '1' => new Message($type, '', [
               'status' => 'parse',
            ]),
            default => $this->parse($type, substr($buffer, $base, $length - 4)),
         };

         break;
      }

      // @ Reclaim consumed buffer immediately when drained, else when head grows large.
      if ($offset === $size) {
         $this->buffer = '';
         $this->offset = 0;
      }
      elseif ($offset >= self::COMPACT_THRESHOLD) {
         $this->buffer = substr($buffer, $offset);
         $this->offset = 0;
      }
      else {
         $this->offset = $offset;
      }

      // :
      return $Message;
   }

   /**
    * Cast cold-path PostgreSQL text values (bytea and temporal OIDs).
    */
   private static function cast (string $value, int $type): DateTimeImmutable|string
   {
      if ($type === 17) {
         if (str_starts_with($value, '\\x')) {
            $binary = hex2bin(substr($value, 2));

            return $binary === false ? $value : $binary;
         }

         return str_contains($value, '\\') ? stripcslashes($value) : $value;
      }

      try {
         return new DateTimeImmutable($value);
      }
      catch (Throwable) {
         return $value;
      }
   }

   /**
    * Parse a complete (cold-path) backend message payload.
    *
    * Hot types (D, Z, C, T, 1, 2) never reach here — decode() reads them
    * straight from the shared buffer.
    */
   private function parse (string $type, string $payload): Message
   {
      return match ($type) {
         'R' => new Message($type, $payload, $this->read($payload, 'auth')),
         'E' => new Message($type, $payload, $this->read($payload, 'errors')),
         'N' => new Message($type, $payload, [
            'notice' => $this->read($payload, 'errors'),
         ]),
         'S' => new Message($type, $payload, $this->read($payload, 'status')),
         'K' => new Message($type, $payload, [
            'process' => $this->unpack('N', $payload, 0),
            'secret' => $this->unpack('N', $payload, 4),
         ]),
         'A' => new Message($type, $payload, $this->read($payload, 'notification')),
         't' => new Message($type, $payload, [
            'parameters' => $this->read($payload, 'oids'),
         ]),
         'n' => new Message($type, $payload, [
            'status' => 'none',
         ]),
         's' => new Message($type, $payload, [
            'status' => 'suspended',
         ]),
         default => new Message($type, $payload),
      };
   }

   /**
    * Read one DataRow (D) field list straight from the stream buffer.
    *
    * Integers are inlined ord() shifts — one method frame per row instead of
    * one unpack() frame per cell; cell strings are the only allocations.
    *
    * @return array<int,null|string>
    */
   private function fetch (string $buffer, int $base, int $end): array
   {
      // ?
      if ($base + 2 > $end) {
         return [];
      }

      $Fields = [];
      $count = (ord($buffer[$base]) << 8) | ord($buffer[$base + 1]);
      $cursor = $base + 2;

      // @@
      for ($index = 0; $index < $count; $index++) {
         if ($cursor + 4 > $end) {
            break;
         }

         $length = (ord($buffer[$cursor]) << 24)
                 | (ord($buffer[$cursor + 1]) << 16)
                 | (ord($buffer[$cursor + 2]) << 8)
                 | ord($buffer[$cursor + 3]);
         $cursor += 4;

         // ? PostgreSQL encodes NULL field values as unsigned -1 (0xFFFFFFFF)
         if ($length === 0xFFFFFFFF) {
            $Fields[] = null;

            continue;
         }

         if ($cursor + $length > $end) {
            break;
         }

         $Fields[] = substr($buffer, $cursor, $length);
         $cursor += $length;
      }

      // :
      return $Fields;
   }

   /**
    * Read one RowDescription (T) column list straight from the stream buffer.
    *
    * @return array<int,array<string,int|string>>
    */
   private function describe (string $buffer, int $base, int $end): array
   {
      // ?
      if ($base + 2 > $end) {
         return [];
      }

      $Fields = [];
      $count = (ord($buffer[$base]) << 8) | ord($buffer[$base + 1]);
      $cursor = $base + 2;

      // @@
      for ($index = 0; $index < $count; $index++) {
         $stop = strpos($buffer, "\0", $cursor);

         if ($stop === false || $stop + 19 > $end) {
            break;
         }

         $name = substr($buffer, $cursor, $stop - $cursor);
         $cursor = $stop + 1;

         $Fields[] = [
            'name' => $name,
            'table' => (ord($buffer[$cursor]) << 24) | (ord($buffer[$cursor + 1]) << 16)
                     | (ord($buffer[$cursor + 2]) << 8) | ord($buffer[$cursor + 3]),
            'attribute' => (ord($buffer[$cursor + 4]) << 8) | ord($buffer[$cursor + 5]),
            'type' => (ord($buffer[$cursor + 6]) << 24) | (ord($buffer[$cursor + 7]) << 16)
                    | (ord($buffer[$cursor + 8]) << 8) | ord($buffer[$cursor + 9]),
            'size' => (ord($buffer[$cursor + 10]) << 8) | ord($buffer[$cursor + 11]),
            'modifier' => (ord($buffer[$cursor + 12]) << 24) | (ord($buffer[$cursor + 13]) << 16)
                        | (ord($buffer[$cursor + 14]) << 8) | ord($buffer[$cursor + 15]),
            'format' => (ord($buffer[$cursor + 16]) << 8) | ord($buffer[$cursor + 17]),
         ];
         $cursor += 18;
      }

      // :
      return $Fields;
   }

   /**
    * Read structured fields from a backend payload.
    *
    * @return array<int|string,mixed>
    */
   private function read (string $payload, string $mode): array
   {
      $Fields = [];
      $offset = 0;
      $size = strlen($payload);

      if ($mode === 'auth') {
         $code = $this->unpack('N', $payload, 0);
         $Fields = [
            'code' => $code,
         ];

         if ($code === 5 && $size >= 8) {
            $Fields['salt'] = substr($payload, 4, 4);
         }

         if ($code === 10) {
            $Fields['mechanisms'] = $this->read(substr($payload, 4), 'strings');
         }

         if ($code === 11 || $code === 12) {
            $Fields['data'] = substr($payload, 4);
         }

         return $Fields;
      }

      if ($mode === 'errors') {
         while ($offset < $size && $payload[$offset] !== "\0") {
            $code = $payload[$offset];
            $offset++;
            $end = strpos($payload, "\0", $offset);

            if ($end === false) {
               break;
            }

            $name = self::ERRORS[$code] ?? $code;
            $Fields[$name] = substr($payload, $offset, $end - $offset);
            $offset = $end + 1;
         }

         return $Fields;
      }

      if ($mode === 'strings') {
         while ($offset < $size && $payload[$offset] !== "\0") {
            $end = strpos($payload, "\0", $offset);

            if ($end === false) {
               break;
            }

            $Fields[] = substr($payload, $offset, $end - $offset);
            $offset = $end + 1;
         }

         return $Fields;
      }

      if ($mode === 'status') {
         $Strings = $this->read($payload, 'strings');

         return [
            'name' => $Strings[0] ?? '',
            'value' => $Strings[1] ?? '',
         ];
      }

      if ($mode === 'notification') {
         if ($size < 4) {
            return $Fields;
         }

         $Strings = $this->read(substr($payload, 4), 'strings');

         return [
            'process' => $this->unpack('N', $payload, 0),
            'channel' => $Strings[0] ?? '',
            'payload' => $Strings[1] ?? '',
         ];
      }

      if ($mode === 'oids') {
         if ($size < 2) {
            return $Fields;
         }

         $count = $this->unpack('n', $payload, 0);
         $offset = 2;

         for ($index = 0; $index < $count; $index++) {
            if ($offset + 4 > $size) {
               break;
            }

            $Fields[] = $this->unpack('N', $payload, $offset);
            $offset += 4;
         }

         return $Fields;
      }

      return $Fields;
   }

   /**
    * Unpack an unsigned integer from a payload offset.
    *
    * Uses raw byte indexing + bit shifting instead of PHP's unpack(), which
    * has to parse the format string and allocate the result array on every
    * call. This path is invoked for every column, row field and OID, so the
    * function-call cost would otherwise dominate decoder time.
    */
   private function unpack (string $format, string $payload, int $offset): int
   {
      $width = $format === 'n' ? 2 : 4;

      if ($offset + $width > strlen($payload)) {
         throw new InvalidArgumentException('PostgreSQL payload ended before integer boundary.');
      }

      if ($format === 'n') {
         return (ord($payload[$offset]) << 8) | ord($payload[$offset + 1]);
      }

      return (ord($payload[$offset]) << 24)
           | (ord($payload[$offset + 1]) << 16)
           | (ord($payload[$offset + 2]) << 8)
           | ord($payload[$offset + 3]);
   }
}
