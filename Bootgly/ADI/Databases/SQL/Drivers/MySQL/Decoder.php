<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Drivers\MySQL;


use function checkdate;
use function count;
use function date_default_timezone_get;
use function gmdate;
use function intdiv;
use function is_finite;
use function is_int;
use function is_string;
use function ord;
use function sprintf;
use function str_pad;
use function str_repeat;
use function strlen;
use function strpos;
use function substr;
use function unpack;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

use Bootgly\ADI\Databases\SQL\Drivers\MySQL\Capabilities;
use Bootgly\ADI\Databases\SQL\Drivers\MySQL\Message;


/**
 * Incremental MySQL wire packet decoder.
 *
 * Splits the byte stream into protocol packets (3-byte little-endian length
 * + sequence id + payload, coalescing 16 MB continuations) and parses packet
 * payloads through phase-specific read modes.
 */
class Decoder
{
   // # Column type codes (protocol::ColumnType)
   public const int TYPE_DECIMAL = 0;
   public const int TYPE_TINY = 1;
   public const int TYPE_SHORT = 2;
   public const int TYPE_LONG = 3;
   public const int TYPE_FLOAT = 4;
   public const int TYPE_DOUBLE = 5;
   public const int TYPE_NULL = 6;
   public const int TYPE_TIMESTAMP = 7;
   public const int TYPE_LONGLONG = 8;
   public const int TYPE_INT24 = 9;
   public const int TYPE_DATE = 10;
   public const int TYPE_TIME = 11;
   public const int TYPE_DATETIME = 12;
   public const int TYPE_YEAR = 13;
   public const int TYPE_VARCHAR = 15;
   public const int TYPE_BIT = 16;
   public const int TYPE_JSON = 245;
   public const int TYPE_NEWDECIMAL = 246;
   public const int TYPE_ENUM = 247;
   public const int TYPE_SET = 248;
   public const int TYPE_TINY_BLOB = 249;
   public const int TYPE_MEDIUM_BLOB = 250;
   public const int TYPE_LONG_BLOB = 251;
   public const int TYPE_BLOB = 252;
   public const int TYPE_VAR_STRING = 253;
   public const int TYPE_STRING = 254;
   public const int TYPE_GEOMETRY = 255;

   // # Column definition flags
   public const int FLAG_UNSIGNED = 0x20;

   /** Maximum single-packet payload — larger payloads continue in the next packet. */
   public const int PAYLOAD_MAX = 0xFFFFFF;

   /** Reclaim consumed buffer head when offset exceeds this threshold. */
   private const int COMPACT_THRESHOLD = 16384;

   // * Config
   // ...

   // * Data
   public string $buffer = '';

   // * Metadata
   private int $offset = 0;
   /** Coalesced payload of a 16 MB packet continuation in progress. */
   private string $fragment = '';
   /**
    * Midnight of 1970-01-01 per default timezone seen (at most 32, then reset): the base binary
    * temporal values are set on.
    *
    * @var array<string,DateTimeImmutable>
    */
   private array $Epochs = [];
   /**
    * Per default timezone and year read so far: the local days (`Ymd` as int) next to a
    * transition of that timezone.
    *
    * @var array<string,array<int,array<int,true>>>
    */
   private array $transitions = [];


   /**
    * Decode wire packets from an incremental byte stream.
    *
    * @return array<int,Message>
    */
   public function decode (string $bytes): array
   {
      if ($bytes !== '') {
         $this->buffer .= $bytes;
      }

      $buffer = $this->buffer;
      $offset = $this->offset;
      $size = strlen($buffer);
      $Messages = [];

      // @@
      while ($size - $offset >= 4) {
         // @ Inline 24-bit unsigned little-endian read + sequence byte.
         $length = ord($buffer[$offset])
                 | (ord($buffer[$offset + 1]) << 8)
                 | (ord($buffer[$offset + 2]) << 16);
         $sequence = ord($buffer[$offset + 3]);

         if ($size - $offset < $length + 4) {
            break;
         }

         $payload = substr($buffer, $offset + 4, $length);
         $offset += $length + 4;

         // ? 16 MB continuation — coalesce until a shorter packet closes it.
         if ($length === self::PAYLOAD_MAX) {
            $this->fragment .= $payload;

            continue;
         }

         if ($this->fragment !== '') {
            $payload = $this->fragment . $payload;
            $this->fragment = '';
         }

         $Messages[] = new Message($sequence, $payload);
      }

      // @ Reclaim the buffer once fully drained or when the consumed prefix grows large.
      if ($offset >= $size) {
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
    * Read structured fields from a packet payload.
    *
    * Modes: `greeting`, `ok`, `error`, `eof`, `column`, `prepared`, `row`
    * (text protocol) and `binary` (binary protocol row). Row modes require
    * the column metadata of the current result set in `$columns`.
    *
    * @param array<int,array<string,int|string>> $columns
    *
    * @return array<int|string,mixed>
    */
   public function read (string $payload, string $mode, array $columns = []): array
   {
      return match ($mode) {
         'greeting' => $this->greet($payload),
         'ok' => $this->confirm($payload),
         'error' => $this->report($payload),
         'eof' => [
            'warnings' => $this->unpack($payload, 1, 2),
            'status' => $this->unpack($payload, 3, 2),
         ],
         'column' => $this->describe($payload),
         'prepared' => [
            'statement' => $this->unpack($payload, 1, 4),
            'columns' => $this->unpack($payload, 5, 2),
            'parameters' => $this->unpack($payload, 7, 2),
         ],
         'row' => $this->fetch($payload, $columns),
         'binary' => $this->extract($payload, $columns),
         default => throw new InvalidArgumentException("MySQL decoder mode is not supported: {$mode}."),
      };
   }

   /**
    * Parse the initial handshake (greeting) packet.
    *
    * @return array<string,int|string>
    */
   private function greet (string $payload): array
   {
      $protocol = ord($payload[0] ?? "\0");

      if ($protocol !== 10) {
         throw new InvalidArgumentException("MySQL handshake protocol is not supported: {$protocol}.");
      }

      $stop = strpos($payload, "\0", 1);

      if ($stop === false) {
         throw new InvalidArgumentException('MySQL greeting is malformed.');
      }

      $version = substr($payload, 1, $stop - 1);
      $cursor = $stop + 1;
      $thread = $this->unpack($payload, $cursor, 4);
      $cursor += 4;
      // ! Scramble part 1 — 8 bytes + 1 filler byte
      $nonce = substr($payload, $cursor, 8);
      $cursor += 9;
      $capabilities = $this->unpack($payload, $cursor, 2);
      $cursor += 2;
      $charset = ord($payload[$cursor] ?? "\0");
      $cursor += 1;
      $status = $this->unpack($payload, $cursor, 2);
      $cursor += 2;
      $capabilities |= $this->unpack($payload, $cursor, 2) << 16;
      $cursor += 2;
      $reserved = ord($payload[$cursor] ?? "\0");
      $cursor += 1 + 10;

      // ? Scramble part 2 — max(13, length - 8) bytes, trailing NUL stripped
      if ($capabilities & Capabilities::SECURE_CONNECTION) {
         $length = $reserved > 21 ? $reserved - 9 : 12;
         $nonce .= substr($payload, $cursor, $length);
         $cursor += $length + 1;
      }

      $plugin = '';

      if ($capabilities & Capabilities::PLUGIN_AUTH) {
         $stop = strpos($payload, "\0", $cursor);
         $plugin = $stop === false
            ? substr($payload, $cursor)
            : substr($payload, $cursor, $stop - $cursor);
      }

      // :
      return [
         'protocol' => $protocol,
         'version' => $version,
         'thread' => $thread,
         'nonce' => $nonce,
         'charset' => $charset,
         'status' => $status,
         'capabilities' => $capabilities,
         'plugin' => $plugin,
      ];
   }

   /**
    * Parse an OK packet.
    *
    * @return array<string,int|string>
    */
   private function confirm (string $payload): array
   {
      $cursor = 1;
      $affected = $this->slice($payload, $cursor);
      // ! A generated id past the sign bit arrives as an exact decimal string —
      //   casting it to int here is what made it negative.
      $inserted = $this->slice($payload, $cursor);

      // :
      return [
         'affected' => $affected ?? 0,
         'inserted' => $inserted ?? 0,
         'status' => $this->unpack($payload, $cursor, 2),
         'warnings' => $this->unpack($payload, $cursor + 2, 2),
      ];
   }

   /**
    * Parse an ERR packet.
    *
    * @return array<string,int|string>
    */
   private function report (string $payload): array
   {
      $code = $this->unpack($payload, 1, 2);
      $cursor = 3;
      $state = '';

      // ? Protocol 4.1 — `#` marker + 5-byte SQL state
      if (($payload[$cursor] ?? '') === '#') {
         $state = substr($payload, $cursor + 1, 5);
         $cursor += 6;
      }

      // :
      return [
         'code' => $code,
         'state' => $state,
         'message' => substr($payload, $cursor),
      ];
   }

   /**
    * Parse a column definition (protocol 4.1) packet.
    *
    * @return array<string,int|string>
    */
   private function describe (string $payload): array
   {
      $cursor = 0;
      $this->skip($payload, $cursor); // catalog
      $this->skip($payload, $cursor); // schema
      $this->skip($payload, $cursor); // table
      $this->skip($payload, $cursor); // original table
      $name = (string) $this->slice($payload, $cursor, true);
      $this->skip($payload, $cursor); // original name
      $cursor += 1; // fixed-length fields marker (0x0C)
      $cursor += 2; // character set
      $length = $this->unpack($payload, $cursor, 4);
      $cursor += 4;
      $type = ord($payload[$cursor] ?? "\0");
      $cursor += 1;
      $flags = $this->unpack($payload, $cursor, 2);
      $cursor += 2;
      $decimals = ord($payload[$cursor] ?? "\0");

      // :
      return [
         'name' => $name,
         'length' => $length,
         'type' => $type,
         'flags' => $flags,
         'decimals' => $decimals,
      ];
   }

   /**
    * Read one text-protocol row into positional values.
    *
    * @param array<int,array<string,int|string>> $columns
    *
    * @return array<int,null|string>
    */
   private function fetch (string $payload, array $columns): array
   {
      $Fields = [];
      $cursor = 0;
      $count = count($columns);

      // @@
      for ($index = 0; $index < $count; $index++) {
         // ? NULL is encoded as 0xFB
         if (($payload[$cursor] ?? '') === "\xFB") {
            $Fields[] = null;
            $cursor++;

            continue;
         }

         $value = $this->slice($payload, $cursor, true);
         $Fields[] = is_string($value) ? $value : null;
      }

      // :
      return $Fields;
   }

   /**
    * Read one binary-protocol row into positional values.
    *
    * @param array<int,array<string,int|string>> $columns
    *
    * @return array<int,mixed>
    */
   private function extract (string $payload, array $columns): array
   {
      $count = count($columns);
      // ! NULL bitmap — offset 2, after the 0x00 packet header
      $bytes = intdiv($count + 9, 8);
      $bitmap = substr($payload, 1, $bytes);
      $cursor = 1 + $bytes;
      $Fields = [];

      // @@
      for ($index = 0; $index < $count; $index++) {
         $bit = $index + 2;

         if ((ord($bitmap[intdiv($bit, 8)] ?? "\0") >> ($bit % 8)) & 1) {
            $Fields[] = null;

            continue;
         }

         $type = (int) ($columns[$index]['type'] ?? self::TYPE_VAR_STRING);
         $flags = (int) ($columns[$index]['flags'] ?? 0);
         $decimals = isset($columns[$index]['decimals']) ? (int) $columns[$index]['decimals'] : null;
         $Fields[] = $this->value($payload, $cursor, $type, $flags, $decimals);
      }

      // :
      return $Fields;
   }

   /**
    * Read one binary-protocol value at the cursor.
    */
   private function value (string $payload, int &$cursor, int $type, int $flags, null|int $decimals = null): mixed
   {
      $unsigned = ($flags & self::FLAG_UNSIGNED) !== 0;

      switch ($type) {
         case self::TYPE_TINY:
            $value = ord($payload[$cursor] ?? "\0");
            $cursor += 1;

            // :
            return $unsigned || $value < 0x80 ? $value : $value - 0x100;

         case self::TYPE_SHORT:
         case self::TYPE_YEAR:
            $value = $this->unpack($payload, $cursor, 2);
            $cursor += 2;

            // :
            return $unsigned || $value < 0x8000 ? $value : $value - 0x10000;

         case self::TYPE_LONG:
         case self::TYPE_INT24:
            $value = $this->unpack($payload, $cursor, 4);
            $cursor += 4;

            // :
            return $unsigned || $value < 0x80000000 ? $value : $value - 0x100000000;

         case self::TYPE_LONGLONG:
            $raw = substr($payload, $cursor, 8);
            $cursor += 8;
            /** @var array{1:int} $parts */
            $parts = unpack('P', $raw);
            $value = $parts[1];

            // ?: Unsigned values beyond PHP_INT_MAX wrap negative — keep them
            //    as exact decimal strings (`%u` reads the raw bits unsigned).
            if ($unsigned && $value < 0) {
               return sprintf('%u', $value);
            }

            // :
            return $value;

         case self::TYPE_FLOAT:
            /** @var array{1:float} $parts */
            $parts = unpack('g', substr($payload, $cursor, 4));
            $cursor += 4;
            $value = $parts[1];

            if (is_finite($value) === false) {
               return $value;
            }

            // : Match the server's text-protocol precision: fixed FLOAT(M,D)
            //   rounds to D decimal places; plain FLOAT (decimals = 31) uses
            //   6 significant digits (FLT_DIG). Locale-independent %F / %h keep
            //   dot decimals intact under comma-decimal LC_NUMERIC locales.
            if ($decimals !== null && $decimals >= 0 && $decimals < 31) {
               return (float) sprintf("%.{$decimals}F", $value);
            }

            return (float) sprintf('%.6h', $value);

         case self::TYPE_DOUBLE:
            /** @var array{1:float} $parts */
            $parts = unpack('e', substr($payload, $cursor, 8));
            $cursor += 8;

            // :
            return $parts[1];

         case self::TYPE_DATE:
         case self::TYPE_DATETIME:
         case self::TYPE_TIMESTAMP:
            // :
            return $this->stamp($payload, $cursor, $type, $decimals);

         case self::TYPE_TIME:
            // :
            return $this->clock($payload, $cursor, $decimals);

         default:
            // :
            return $this->slice($payload, $cursor, true);
      }
   }

   /**
    * Read one binary date/datetime/timestamp value.
    *
    * A valid date away from any transition of the default timezone is built
    * straight from the wire components on a per-timezone epoch — the instant
    * `new DateTimeImmutable("Y-m-d H:i:s.u")` gives, without formatting a string
    * only to parse it back. Every other value (out-of-range parts, invalid
    * dates, years outside 1901–2099, days next to a DST or offset change, where
    * `setTime()` would keep the midnight offset of an ambiguous hour) takes the
    * constructor as before. Zero, partial-zero and impossible calendar dates
    * (such as `2021-02-31` under `ALLOW_INVALID_DATES`) cannot be represented
    * without rolling in `DateTimeImmutable` and stay exact wire strings.
    */
   private function stamp (string $payload, int &$cursor, int $type, null|int $decimals = null): DateTimeImmutable|string
   {
      $length = ord($payload[$cursor] ?? "\0");
      $cursor += 1;

      // ? Zero length encodes the zero date/datetime/timestamp
      if ($length === 0) {
         if ($type === self::TYPE_DATE) {
            return '0000-00-00';
         }

         if ($decimals !== null && $decimals > 0 && $decimals <= 6) {
            return '0000-00-00 00:00:00.' . str_repeat('0', $decimals);
         }

         return '0000-00-00 00:00:00';
      }

      $year = $this->unpack($payload, $cursor, 2);
      $month = ord($payload[$cursor + 2] ?? "\0");
      $day = ord($payload[$cursor + 3] ?? "\0");
      $hour = 0;
      $minute = 0;
      $second = 0;
      $micro = 0;

      if ($length >= 7) {
         $hour = ord($payload[$cursor + 4] ?? "\0");
         $minute = ord($payload[$cursor + 5] ?? "\0");
         $second = ord($payload[$cursor + 6] ?? "\0");
      }

      if ($length >= 11) {
         $micro = $this->unpack($payload, $cursor + 7, 4);
      }

      $cursor += $length;

      // ?: Fast path — a valid date, away from every transition of the zone
      if (
         $year >= 1901 && $year <= 2099
         && $hour <= 23 && $minute <= 59 && $second <= 59 && $micro <= 999999
         && checkdate($month, $day, $year)
      ) {
         try {
            // ! Epoch of the current default timezone
            $zone = date_default_timezone_get();
            $Epoch = $this->Epochs[$zone] ?? null;
            if ($Epoch === null) {
               // ? Bound the per-timezone caches: an application may switch among many zones
               if (count($this->Epochs) >= 32) {
                  $this->Epochs = [];
                  $this->transitions = [];
               }

               $Epoch = new DateTimeImmutable('1970-01-01 00:00:00');
               $this->Epochs[$zone] = $Epoch;
            }

            // ! Transition days of the value's year, under both offsets, ±1 day
            if (isset($this->transitions[$zone][$year]) === false) {
               $begin = $Epoch->setDate($year, 1, 1)->getTimestamp() - 259200;
               $end = $Epoch->setDate($year + 1, 1, 1)->getTimestamp() + 259200;
               $Transitions = $Epoch->getTimezone()->getTransitions($begin, $end) ?: [];
               $days = [];
               $previous = null;
               // @@ Mark the local day of each transition
               foreach ($Transitions as $Transition) {
                  foreach ([$previous ?? $Transition['offset'], $Transition['offset']] as $offset) {
                     foreach ([-86400, 0, 86400] as $padding) {
                        $days[(int) gmdate('Ymd', $Transition['ts'] + $offset + $padding)] = true;
                     }
                  }

                  $previous = $Transition['offset'];
               }

               $this->transitions[$zone][$year] = $days;
            }

            if (isset($this->transitions[$zone][$year][$year * 10000 + $month * 100 + $day]) === false) {
               // :
               return $Epoch
                  ->setDate($year, $month, $day)
                  ->setTime($hour, $minute, $second, $micro);
            }
         }
         catch (Throwable) {
            // ? A broken timezone database: the string path below decides
         }
      }

      // @ Everything else: the string form, parsed by the constructor
      $value = sprintf('%04d-%02d-%02d', $year, $month, $day);
      $timed = $length >= 7 || ($type !== self::TYPE_DATE && $decimals !== null);
      if ($timed) {
         $value .= sprintf(' %02d:%02d:%02d', $hour, $minute, $second);
      }
      if ($decimals !== null && $decimals > 0 && $decimals <= 6 && $timed && $micro <= 999999) {
         $value .= '.' . substr(sprintf('%06d', $micro), 0, $decimals);
      }
      elseif ($length >= 11) {
         $value .= sprintf('.%06d', $micro);
      }

      // ? Zero, partial-zero, or impossible calendar dates (e.g. 2021-02-31
      //   under ALLOW_INVALID_DATES) cannot be represented without rolling in
      //   DateTimeImmutable.
      if (checkdate($month, $day, $year) === false) {
         return $value;
      }

      try {
         // :
         return new DateTimeImmutable($value);
      }
      catch (Throwable) {
         // :
         return $value;
      }
   }

   /**
    * Read one binary time (duration) value.
    */
   private function clock (string $payload, int &$cursor, null|int $decimals = null): string
   {
      $length = ord($payload[$cursor] ?? "\0");
      $cursor += 1;

      $scale = $decimals !== null && $decimals > 0 && $decimals <= 6 ? $decimals : null;

      // ? Zero length encodes 00:00:00 (with fractional zeros when column has fsp)
      if ($length === 0) {
         return $scale !== null
            ? '00:00:00.' . str_repeat('0', $scale)
            : '00:00:00';
      }

      $negative = ord($payload[$cursor] ?? "\0") === 1;
      $days = $this->unpack($payload, $cursor + 1, 4);
      $hours = ord($payload[$cursor + 5] ?? "\0") + ($days * 24);
      $minutes = ord($payload[$cursor + 6] ?? "\0");
      $seconds = ord($payload[$cursor + 7] ?? "\0");
      $value = sprintf('%s%02d:%02d:%02d', $negative ? '-' : '', $hours, $minutes, $seconds);

      $micro = $length >= 12 ? $this->unpack($payload, $cursor + 8, 4) : 0;
      if ($scale !== null) {
         $value .= '.' . substr(sprintf('%06d', $micro), 0, $scale);
      }
      elseif ($length >= 12 && ($decimals === null || $decimals > 6)) {
         $value .= sprintf('.%06d', $micro);
      }

      $cursor += $length;

      // :
      return $value;
   }

   /**
    * Read one length-encoded string at the cursor.
    */
   public function slice (string $payload, int &$cursor, bool $string = false): null|int|string
   {
      $first = ord($payload[$cursor] ?? "\0");

      // ? 0xFB encodes NULL in length-encoded integer position
      if ($first === 0xFB) {
         $cursor += 1;

         return null;
      }

      // ! Header width and encoded length, read without moving the cursor: a
      //   length the payload cannot address must leave it where it was.
      if ($first < 0xFB) {
         $header = 1;
         $length = $first;
      }
      elseif ($first === 0xFC) {
         $header = 3;
         $length = $this->unpack($payload, $cursor + 1, 2);
      }
      elseif ($first === 0xFD) {
         $header = 4;
         $length = $this->unpack($payload, $cursor + 1, 3);
      }
      else {
         $header = 9;
         $length = $this->extend($payload, $cursor + 1);
      }

      // ?: Length-encoded integer position — return the integer itself
      if ($string === false) {
         $cursor += $header;

         return $length;
      }

      // ? A string length no packet can hold is framing corruption, not data:
      //   `decode()` coalesces 16 MB continuations, so the complete logical
      //   packet is always in hand here.
      if (is_int($length) === false || $cursor + $header + $length > strlen($payload)) {
         throw new InvalidArgumentException(
            "MySQL length-encoded string overruns the packet: {$length} bytes at offset {$cursor}."
         );
      }

      $cursor += $header;
      $value = substr($payload, $cursor, $length);
      $cursor += $length;

      // :
      return $value;
   }

   /**
    * Skip one length-encoded string at the cursor.
    */
   private function skip (string $payload, int &$cursor): void
   {
      $this->slice($payload, $cursor, true);
   }

   /**
    * Unpack an unsigned 64-bit little-endian integer from a payload offset.
    *
    * Widths up to 4 bytes fit a PHP int with room to spare; 8 bytes do not —
    * bit 63 would land on PHP's sign bit and turn a protocol-unsigned value
    * negative. Padding a short tail with NULs keeps `unpack()`'s tolerance for
    * a truncated payload (a missing byte reads as zero).
    */
   private function extend (string $payload, int $offset): int|string
   {
      /** @var array{1:int} $parts */
      $parts = unpack('P', str_pad(substr($payload, $offset, 8), 8, "\0"));
      $value = $parts[1];

      // ?: Bit 63 set — no PHP int is wide enough, so keep the value exact as
      //    a decimal string, the contract TYPE_LONGLONG already uses.
      return $value < 0 ? sprintf('%u', $value) : $value;
   }

   /**
    * Unpack an unsigned little-endian integer from a payload offset.
    */
   public function unpack (string $payload, int $offset, int $width): int
   {
      $size = strlen($payload);
      $value = 0;

      // @@
      for ($index = 0; $index < $width; $index++) {
         if ($offset + $index >= $size) {
            break;
         }

         $value |= ord($payload[$offset + $index]) << ($index * 8);
      }

      // :
      return $value;
   }
}
