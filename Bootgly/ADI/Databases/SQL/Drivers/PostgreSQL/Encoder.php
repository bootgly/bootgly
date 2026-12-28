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
use function implode;
use function is_array;
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function is_nan;
use function is_scalar;
use function is_string;
use function pack;
use function sprintf;
use function str_contains;
use function strlen;
use function strtolower;
use function strtr;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ADI\Databases\SQL\Config;


/**
 * PostgreSQL frontend message encoder.
 */
class Encoder
{
   public const string STARTUP = 'startup';
   public const string PASSWORD = 'password';
   public const string BIND = 'bind';
   public const string CANCEL = 'cancel';
   public const string CLOSE = 'close';
   public const string DESCRIBE = 'describe';
   public const string EXECUTE = 'execute';
   public const string PARSE = 'parse';
   public const string QUERY = 'query';
   public const string RESPONSE = 'response';
   public const string SASL = 'sasl';
   public const string SSL = 'ssl';
   public const string SYNC = 'sync';

   /** Precomputed Sync packet — its 5-byte wire form is constant. */
   public const string SYNC_BYTES = "S\x00\x00\x00\x04";
   /** Precomputed Execute packet for the unnamed portal (unlimited rows). */
   public const string EXECUTE_BYTES = "E\x00\x00\x00\x09\x00\x00\x00\x00\x00";

   // * Config
   // ...

   // * Data
   // ...

   // * Metadata
   // ...


   /**
    * Encode a PostgreSQL frontend message.
    *
    * The payload stays out of a stack trace: it may be the password, the
    * SCRAM proof or the cancellation key.
    */
   public function encode (string $message, #[SensitiveParameter] mixed $payload = null): string
   {
      return match ($message) {
         self::STARTUP => $this->start($payload),
         self::PASSWORD => $this->authenticate($payload),
         self::BIND => $this->bind($payload),
         self::CANCEL => $this->cancel($payload),
         self::CLOSE => $this->close($payload),
         self::DESCRIBE => $this->describe($payload),
         self::EXECUTE => $this->execute($payload),
         self::PARSE => $this->parse($payload),
         self::QUERY => $this->query($payload),
         self::RESPONSE => $this->reply($payload),
         self::SASL => $this->negotiate($payload),
         self::SSL => $this->secure(),
         self::SYNC => $this->sync(),
         default => throw new InvalidArgumentException("PostgreSQL message is not supported: {$message}."),
      };
   }

   /**
    * Encode a StartupMessage: `user`, `database`, the pinned
    * `Config::PINNED_PARAMETERS` (`client_encoding` UTF8, ISO `DateStyle`,
    * `standard_conforming_strings` on), then the config's session parameters
    * in their given order — `application_name` is `Bootgly` unless they name
    * one.
    *
    * @throws InvalidArgumentException when the payload is not a SQL Config, or
    *   its `username` or `database` holds a NUL byte.
    */
   private function start (mixed $payload): string
   {
      if ($payload instanceof Config === false) {
         throw new InvalidArgumentException('PostgreSQL startup payload must be a SQL Config.');
      }
      // ? The config refuses a NUL in either; a Config changed after it was
      //   built must not end a value early and frame fields it never named.
      if (str_contains($payload->username, "\0") || str_contains($payload->database, "\0")) {
         throw new InvalidArgumentException('PostgreSQL startup username and database must not contain a NUL byte.');
      }

      // ! The config admitted every name and value (identifier names, no
      //   reserved or pinned name, no NUL byte, a message within the server's
      //   limit), so each pair is framed as written.
      $pinned = '';
      $parameters = '';
      $named = false;

      // @@
      foreach (Config::PINNED_PARAMETERS as $name => $value) {
         $pinned = "{$pinned}{$name}\0{$value}\0";
      }
      foreach ($payload->parameters as $name => $value) {
         $named = $named || strtolower($name) === 'application_name';
         $parameters = "{$parameters}{$name}\0{$value}\0";
      }

      $application = $named ? '' : "application_name\0Bootgly\0";
      $body = "user\0{$payload->username}\0database\0{$payload->database}\0{$pinned}{$application}{$parameters}\0";
      $length = pack('N', strlen($body) + 8);
      $version = pack('N', 196608);

      return "{$length}{$version}{$body}";
   }

   /**
    * Encode a CancelRequest packet.
    */
   private function cancel (#[SensitiveParameter] mixed $payload): string
   {
      if (is_array($payload) === false || is_int($payload['process'] ?? null) === false || is_int($payload['secret'] ?? null) === false) {
         throw new InvalidArgumentException('PostgreSQL CancelRequest payload must contain process and secret integers.');
      }

      $body = pack('N', 80877102) . pack('N', $payload['process']) . pack('N', $payload['secret']);
      $length = pack('N', strlen($body) + 4);

      return "{$length}{$body}";
   }

   /**
    * Encode a Close statement or portal message.
    */
   private function close (mixed $payload): string
   {
      if (is_array($payload) === false || is_string($payload['type'] ?? null) === false || is_string($payload['name'] ?? null) === false) {
         throw new InvalidArgumentException('PostgreSQL Close payload must contain type and name strings.');
      }

      $type = $payload['type'];

      if ($type !== 'S' && $type !== 'P') {
         throw new InvalidArgumentException('PostgreSQL Close type must be statement or portal.');
      }

      $name = $payload['name'];
      $body = "{$type}{$name}\0";
      $length = pack('N', strlen($body) + 4);

      return "C{$length}{$body}";
   }

   /**
    * Encode a PasswordMessage.
    */
   private function authenticate (#[SensitiveParameter] mixed $payload): string
   {
      if (is_string($payload) === false) {
         throw new InvalidArgumentException('PostgreSQL password payload must be a string.');
      }

      $length = pack('N', strlen($payload) + 5);

      return "p{$length}{$payload}\0";
   }

   /**
    * Encode a SASLInitialResponse message.
    */
   private function negotiate (mixed $payload): string
   {
      if (is_array($payload) === false || is_string($payload['mechanism'] ?? null) === false || is_string($payload['response'] ?? null) === false) {
         throw new InvalidArgumentException('PostgreSQL SASL payload must contain mechanism and response strings.');
      }

      $mechanism = $payload['mechanism'];
      $response = $payload['response'];
      $responseLength = pack('N', strlen($response));
      $length = pack('N', strlen($mechanism) + strlen($response) + 9);

      return "p{$length}{$mechanism}\0{$responseLength}{$response}";
   }

   /**
    * Encode a SASLResponse message.
    */
   private function reply (#[SensitiveParameter] mixed $payload): string
   {
      if (is_string($payload) === false) {
         throw new InvalidArgumentException('PostgreSQL SASL response payload must be a string.');
      }

      $length = pack('N', strlen($payload) + 4);

      return "p{$length}{$payload}";
   }

   /**
    * Encode a Simple Query message.
    */
   public function query (mixed $payload): string
   {
      if (is_string($payload) === false) {
         throw new InvalidArgumentException('PostgreSQL query payload must be a string.');
      }

      $length = pack('N', strlen($payload) + 5);

      return "Q{$length}{$payload}\0";
   }

   /**
    * Encode a Parse message.
    */
   public function parse (mixed $payload): string
   {
      if (is_array($payload) === false || is_string($payload['statement'] ?? null) === false || is_string($payload['sql'] ?? null) === false) {
         throw new InvalidArgumentException('PostgreSQL Parse payload must contain statement and sql strings.');
      }

      $statement = $payload['statement'];
      $SQL = $payload['sql'];
      $types = is_array($payload['types'] ?? null) ? $payload['types'] : [];
      $typeCount = pack('n', count($types));
      $typeBytes = '';

      foreach ($types as $type) {
         $type = is_scalar($type) ? (int) $type : 0;
         $typeBytes .= pack('N', $type);
      }

      $body = "{$statement}\0{$SQL}\0{$typeCount}{$typeBytes}";
      $length = pack('N', strlen($body) + 4);

      return "P{$length}{$body}";
   }

   /**
    * Encode a Bind message with per-parameter format selection.
    */
   public function bind (mixed $payload): string
   {
      if (is_array($payload) === false || is_string($payload['portal'] ?? null) === false || is_string($payload['statement'] ?? null) === false) {
         throw new InvalidArgumentException('PostgreSQL Bind payload must contain portal and statement strings.');
      }

      $portal = $payload['portal'];
      $statement = $payload['statement'];
      $parameters = is_array($payload['parameters'] ?? null) ? $payload['parameters'] : [];
      $types = is_array($payload['types'] ?? null) ? $payload['types'] : [];
      $formatBytes = '';
      $parameterBytes = '';
      $binary = false;
      $position = 0;

      // @@ Single pass: resolve parameter format and wire bytes together
      foreach ($parameters as $parameter) {
         $type = is_scalar($types[$position] ?? null) ? (int) $types[$position] : 0;
         $format = $this->select($type, $parameter);
         if ($format === 1) {
            $binary = true;
            $formatBytes .= "\x00\x01";
         }
         else {
            $formatBytes .= "\x00\x00";
         }

         $encoded = $this->format($parameter, $type, $format);
         if ($encoded === null) {
            $parameterBytes .= "\xFF\xFF\xFF\xFF";
         }
         else {
            $parameterLength = pack('N', strlen($encoded));
            $parameterBytes .= "{$parameterLength}{$encoded}";
         }

         $position++;
      }

      $formatCount = $binary === false
         ? "\x00\x00"
         : pack('n', $position) . $formatBytes;
      $parameterCount = pack('n', $position);
      $body = "{$portal}\0{$statement}\0{$formatCount}{$parameterCount}{$parameterBytes}\x00\x00";
      $length = pack('N', strlen($body) + 4);

      return "B{$length}{$body}";
   }

   /**
    * Encode a Describe statement or portal message.
    */
   public function describe (mixed $payload): string
   {
      $type = 'P';
      $name = '';

      if (is_string($payload)) {
         $name = $payload;
      }
      else if (is_array($payload) && is_string($payload['type'] ?? null) && is_string($payload['name'] ?? null)) {
         $type = $payload['type'];
         $name = $payload['name'];
      }
      else {
         throw new InvalidArgumentException('PostgreSQL Describe payload must be a portal string or type/name array.');
      }

      if ($type !== 'S' && $type !== 'P') {
         throw new InvalidArgumentException('PostgreSQL Describe type must be statement or portal.');
      }

      $body = "{$type}{$name}\0";
      $length = pack('N', strlen($body) + 4);

      return "D{$length}{$body}";
   }

   /**
    * Encode an Execute message.
    */
   public function execute (mixed $payload): string
   {
      if (is_string($payload) === false) {
         throw new InvalidArgumentException('PostgreSQL Execute payload must be a portal string.');
      }

      if ($payload === '') {
         return self::EXECUTE_BYTES;
      }

      $rows = pack('N', 0);
      $body = "{$payload}\0{$rows}";
      $length = pack('N', strlen($body) + 4);

      return "E{$length}{$body}";
   }

   /**
    * Encode an SSLRequest message.
    */
   private function secure (): string
   {
      $length = pack('N', 8);
      $code = pack('N', 80877103);

      return "{$length}{$code}";
   }

   /**
    * Encode a Sync message.
    */
   public function sync (): string
   {
      return self::SYNC_BYTES;
   }

   /**
    * Format a PHP value as PostgreSQL parameter bytes.
    */
   private function format (mixed $value, int $type = 0, int $format = 0): null|string
   {
      if ($value === null) {
         return null;
      }

      if ($format === 1) {
         return $this->pack($value, $type);
      }

      if (is_bool($value)) {
         return $value ? 't' : 'f';
      }

      // ? Floats — shortest round-trip rendering (the backend parses the text
      //   itself, so no digits may be lost on the way out).
      if (is_float($value)) {
         return $this->render($value);
      }

      if (is_scalar($value)) {
         return (string) $value;
      }

      if (is_array($value)) {
         return $this->compose($value);
      }

      throw new InvalidArgumentException('PostgreSQL parameter must be scalar, array or null.');
   }

   /**
    * Compose one 1D PHP array as a PostgreSQL text-format array literal (`{...}`).
    *
    * Values are iterated in order so sparse keys (e.g. from `array_filter()`)
    * encode cleanly. Every string element is double-quoted and backslash-escaped
    * (`\` and `"`), keeping empty strings, literal `NULL`/`null`, delimiters,
    * braces, whitespace and Unicode unambiguous across `text[]`, `varchar[]`,
    * `char(N)[]`, `uuid[]` and other array column types.
    *
    * @param array<array-key,mixed> $values
    */
   private function compose (array $values): string
   {
      // ?:
      if ($values === []) {
         return '{}';
      }

      $items = [];

      // @@
      foreach ($values as $item) {
         if ($item === null) {
            $items[] = 'NULL';

            continue;
         }

         if (is_bool($item)) {
            $items[] = $item ? 't' : 'f';

            continue;
         }

         if (is_int($item)) {
            $items[] = (string) $item;

            continue;
         }

         if (is_float($item)) {
            $items[] = $this->render($item);

            continue;
         }

         if (is_string($item)) {
            if (str_contains($item, "\0")) {
               throw new InvalidArgumentException('PostgreSQL array string element must not contain a NUL byte.');
            }

            $escaped = strtr($item, [
               '\\' => '\\\\',
               '"' => '\\"',
            ]);
            $items[] = "\"{$escaped}\"";

            continue;
         }

         throw new InvalidArgumentException('PostgreSQL array parameter elements must be scalar or null.');
      }

      $body = implode(',', $items);

      // :
      return "{{$body}}";
   }

   /**
    * Render one float as the shortest text that reads back identically.
    *
    * Neither `var_export()` nor a `(string)` cast can be used here: their digit
    * counts follow the `serialize_precision` and `precision` inis, so the same
    * double would reach the backend differently on two installations.
    */
   private function render (float $value): string
   {
      // ?: Non-finite values carry no digits — these spellings are the ones
      //    PostgreSQL parses and emits itself.
      if (is_finite($value) === false) {
         if (is_nan($value)) {
            return 'NaN';
         }

         return $value > 0 ? 'Infinity' : '-Infinity';
      }

      // @@ Digits — 17 significant digits always round-trip a double; shorter
      //    renderings are tried first so ordinary values stay readable. `%H`
      //    stays locale-independent (always `.` decimal point, never `,`).
      foreach ([15, 16, 17] as $digits) {
         $rendered = sprintf("%.{$digits}H", $value);

         if ((float) $rendered === $value) {
            // :
            return $rendered;
         }
      }

      // :
      return sprintf('%.17H', $value);
   }

   /**
    * Select one PostgreSQL parameter format code by OID and PHP value.
    */
   private function select (int $type, mixed $value): int
   {
      // : Binary only when the PHP value provably fits the declared OID —
      //   anything else travels as text so the backend validates it itself.
      return match ($type) {
         16 => is_bool($value) ? 1 : 0,
         21 => is_int($value) && $value >= -32768 && $value <= 32767 ? 1 : 0,
         23 => is_int($value) && $value >= -2147483648 && $value <= 2147483647 ? 1 : 0,
         700, 701 => is_float($value) ? 1 : 0,
         default => 0,
      };
   }

   /**
    * Pack one PHP value as a PostgreSQL binary parameter.
    */
   private function pack (mixed $value, int $type): string
   {
      // : Every arm validates the PHP value against the declared OID — a
      //   mismatch throws instead of masking bytes into a wrong-but-valid row.
      return match ($type) {
         16 => match ($value) {
            true => "\x01",
            false => "\x00",
            default => throw new InvalidArgumentException('PostgreSQL binary boolean parameter must be a bool.'),
         },
         21 => is_int($value) && $value >= -32768 && $value <= 32767
            ? pack('n', $value)
            : throw new InvalidArgumentException('PostgreSQL binary smallint parameter is out of range.'),
         23 => is_int($value) && $value >= -2147483648 && $value <= 2147483647
            ? pack('N', $value)
            : throw new InvalidArgumentException('PostgreSQL binary integer parameter is out of range.'),
         700 => is_float($value)
            ? pack('G', $value)
            : throw new InvalidArgumentException('PostgreSQL binary real parameter must be a float.'),
         701 => is_float($value)
            ? pack('E', $value)
            : throw new InvalidArgumentException('PostgreSQL binary double parameter must be a float.'),
         default => throw new InvalidArgumentException('PostgreSQL binary parameter type is unsupported.'),
      };
   }
}
