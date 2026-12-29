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


use function chr;
use function count;
use function intdiv;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function ord;
use function pack;
use function str_contains;
use function str_repeat;
use function strlen;
use function strspn;
use function strtr;
use function substr;
use DateTimeInterface;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ADI\Database\Config;
use Bootgly\ADI\Databases\SQL\Drivers\MySQL\Capabilities;
use Bootgly\ADI\Databases\SQL\Drivers\MySQL\Decoder;


/**
 * MySQL client packet encoder.
 *
 * Builds complete wire packets — 3-byte little-endian payload length +
 * sequence id + payload — splitting payloads at the 16 MB boundary.
 */
class Encoder
{
   public const string SSL = 'ssl';
   public const string RESPONSE = 'response';
   public const string AUTH = 'auth';
   public const string QUERY = 'query';
   public const string PREPARE = 'prepare';
   public const string EXECUTE = 'execute';
   public const string CLOSE = 'close';

   // # Command bytes (protocol::Command)
   public const string COM_QUERY = "\x03";
   public const string COM_STMT_PREPARE = "\x16";
   public const string COM_STMT_EXECUTE = "\x17";
   public const string COM_STMT_CLOSE = "\x19";

   // # Types of bound values (`Decoder::TYPE_*`), each with the flag byte of a signed one
   private const string DOUBLE = "\x05\x00";
   private const string LONGLONG = "\x08\x00";
   private const string NULL = "\x06\x00";
   private const string TINY = "\x01\x00";
   private const string VAR_STRING = "\xFD\x00";

   /** Client-side maximum packet size announced during the handshake. */
   private const int PACKET_MAX = 16777216;

   // * Config
   // ...

   // * Data
   // ...

   // * Metadata
   // ...


   /**
    * Encode a MySQL client packet.
    *
    * The payload stays out of a stack trace: it may be the password or the
    * scramble derived from it.
    */
   public function encode (string $message, #[SensitiveParameter] mixed $payload = null, int $sequence = 0): string
   {
      return match ($message) {
         self::SSL => $this->secure($payload, $sequence),
         self::RESPONSE => $this->respond($payload, $sequence),
         self::AUTH => $this->reply($payload, $sequence),
         self::QUERY => $this->query($payload),
         self::PREPARE => $this->prepare($payload),
         self::EXECUTE => $this->execute($payload),
         self::CLOSE => $this->close($payload),
         default => throw new InvalidArgumentException("MySQL message is not supported: {$message}."),
      };
   }

   /**
    * Frame one payload into wire packets, splitting at the 16 MB boundary.
    *
    * The payload stays out of a stack trace: an authentication packet's is
    * the password or the scramble derived from it.
    */
   public function frame (#[SensitiveParameter] string $payload, int $sequence = 0): string
   {
      $size = strlen($payload);

      // ?: Common case — single packet
      if ($size < Decoder::PAYLOAD_MAX) {
         return pack('V', $size | ($sequence << 24)) . $payload;
      }

      $packets = '';
      $offset = 0;

      // @@ Full 16 MB chunks + the closing shorter packet (possibly empty)
      while (true) {
         $chunk = substr($payload, $offset, Decoder::PAYLOAD_MAX);
         $length = strlen($chunk);
         $packets .= pack('V', $length | ($sequence << 24)) . $chunk;
         $sequence = ($sequence + 1) & 0xFF;
         $offset += $length;

         if ($length < Decoder::PAYLOAD_MAX) {
            break;
         }
      }

      // :
      return $packets;
   }

   /**
    * Encode an SSLRequest packet (32-byte handshake prefix).
    */
   private function secure (mixed $payload, int $sequence): string
   {
      if (is_array($payload) === false || is_int($payload['capabilities'] ?? null) === false) {
         throw new InvalidArgumentException('MySQL SSLRequest payload must contain the capabilities integer.');
      }

      $body = pack('V', $payload['capabilities'])
         . pack('V', self::PACKET_MAX)
         . chr(Capabilities::CHARSET_UTF8MB4)
         . str_repeat("\0", 23);

      // :
      return $this->frame($body, $sequence);
   }

   /**
    * Encode a HandshakeResponse41 packet.
    */
   private function respond (#[SensitiveParameter] mixed $payload, int $sequence): string
   {
      if (
         is_array($payload) === false
         || is_int($payload['capabilities'] ?? null) === false
         || is_string($payload['auth'] ?? null) === false
         || is_string($payload['plugin'] ?? null) === false
         || ($payload['config'] ?? null) instanceof Config === false
      ) {
         throw new InvalidArgumentException('MySQL handshake response payload must contain capabilities, auth, plugin and config.');
      }

      $capabilities = $payload['capabilities'];
      $Config = $payload['config'];

      // ? Both are NUL-terminated on the wire, and stay writable after the
      //   config admitted them: a NUL would end one early and frame the rest
      if (str_contains($Config->username, "\0") || str_contains($Config->database, "\0")) {
         throw new InvalidArgumentException('MySQL handshake username and database must not contain a NUL byte.');
      }

      $body = pack('V', $capabilities)
         . pack('V', self::PACKET_MAX)
         . chr(Capabilities::CHARSET_UTF8MB4)
         . str_repeat("\0", 23)
         . "{$Config->username}\0"
         . $this->pack(strlen($payload['auth'])) . $payload['auth'];

      if ($capabilities & Capabilities::CONNECT_WITH_DB) {
         $body .= "{$Config->database}\0";
      }

      if ($capabilities & Capabilities::PLUGIN_AUTH) {
         $body .= "{$payload['plugin']}\0";
      }

      // :
      return $this->frame($body, $sequence);
   }

   /**
    * Encode a raw authentication continuation packet.
    */
   private function reply (#[SensitiveParameter] mixed $payload, int $sequence): string
   {
      if (is_string($payload) === false) {
         throw new InvalidArgumentException('MySQL authentication payload must be a string.');
      }

      // :
      return $this->frame($payload, $sequence);
   }

   /**
    * Encode a COM_QUERY command packet.
    */
   private function query (mixed $payload): string
   {
      if (is_string($payload) === false) {
         throw new InvalidArgumentException('MySQL query payload must be a SQL string.');
      }

      // : Command packets always restart the sequence at 0
      return $this->frame(self::COM_QUERY . $payload, 0);
   }

   /**
    * Encode a COM_STMT_PREPARE command packet.
    */
   private function prepare (mixed $payload): string
   {
      if (is_string($payload) === false) {
         throw new InvalidArgumentException('MySQL prepare payload must be a SQL string.');
      }

      // :
      return $this->frame(self::COM_STMT_PREPARE . $payload, 0);
   }

   /**
    * Bind the parameters of one COM_STMT_EXECUTE: NULL bitmap, the flag that
    * says types follow, one type of two bytes per value, and the values.
    *
    * @param array<int|string,mixed> $parameters
    * @param string $types Receives the types alone, an integer for a boolean:
    *    MySQL resolves both to the same type.
    */
   public function bind (#[SensitiveParameter] array $parameters, string &$types = ''): string
   {
      $types = '';
      $count = count($parameters);

      // ?:
      if ($count === 0) {
         return '';
      }

      $bitmap = str_repeat("\0", intdiv($count + 7, 8));
      $values = '';
      $index = 0;
      $tiny = false;

      // @@
      foreach ($parameters as $parameter) {
         if (is_int($parameter)) {
            $types .= self::LONGLONG;
            $values .= pack('P', $parameter);
         }
         elseif (is_string($parameter)) {
            $types .= self::VAR_STRING;
            $values .= $this->pack(strlen($parameter)) . $parameter;
         }
         elseif ($parameter === null) {
            // @ Set its NULL bit (a byte OR one bit is a byte: `& 0xFF` is a no-op)
            $bitmap[intdiv($index, 8)] = chr((ord($bitmap[intdiv($index, 8)]) | (1 << ($index % 8))) & 0xFF);
            $types .= self::NULL;
         }
         elseif (is_bool($parameter)) {
            $tiny = true;
            $types .= self::TINY;
            $values .= $parameter ? "\x01" : "\x00";
         }
         elseif (is_float($parameter)) {
            $types .= self::DOUBLE;
            $values .= pack('e', $parameter);
         }
         elseif ($parameter instanceof DateTimeInterface) {
            $formatted = $parameter->format('Y-m-d H:i:s.u');
            $types .= self::VAR_STRING;
            $values .= $this->pack(strlen($formatted)) . $formatted;
         }
         else {
            throw new InvalidArgumentException("MySQL cannot bind the parameter at position {$index}.");
         }

         $index++;
      }

      $bound = "{$bitmap}\x01{$types}{$values}";

      if ($tiny) {
         $types = strtr($types, self::TINY, self::LONGLONG);
      }

      // :
      return $bound;
   }

   /**
    * Merge the types two calls bound to one statement, or answer `null` when
    * they differ: a placeholder of two types, or another number of them. A
    * null takes the type of the other call.
    */
   public function merge (string $known, string $types): null|string
   {
      // ?
      if (strlen($known) !== strlen($types)) {
         return null;
      }

      // ! One bit per type: `|` keeps a letter with itself or with `@`, and any
      //   other pair leaves the alphabet.
      $merged = strtr($known, "\x00\x05\x06\x08\xFD", '@D@AH')
         | strtr($types, "\x00\x05\x06\x08\xFD", '@D@AH');

      // ?
      if (strspn($merged, '@ADH') !== strlen($merged)) {
         return null;
      }

      // :
      return strtr($merged, [
         '@@' => self::NULL,
         'A@' => self::LONGLONG,
         'D@' => self::DOUBLE,
         'H@' => self::VAR_STRING,
      ]);
   }

   /**
    * Encode a COM_STMT_EXECUTE command packet (binary protocol).
    *
    * The parameters are the values, or what `bind()` made of them.
    */
   private function execute (#[SensitiveParameter] mixed $payload): string
   {
      $parameters = is_array($payload) ? $payload['parameters'] ?? null : null;

      if (
         is_array($payload) === false
         || is_int($payload['statement'] ?? null) === false
         || (is_array($parameters) === false && is_string($parameters) === false)
      ) {
         throw new InvalidArgumentException('MySQL execute payload must contain the statement id and parameters.');
      }

      $statement = pack('V', $payload['statement']);
      $bound = is_string($parameters) ? $parameters : $this->bind($parameters);

      // : Statement id, CURSOR_TYPE_NO_CURSOR and iteration count 1 before the values
      return $this->frame(self::COM_STMT_EXECUTE . "{$statement}\x00\x01\x00\x00\x00{$bound}", 0);
   }

   /**
    * Encode a COM_STMT_CLOSE command packet (no server response).
    */
   private function close (mixed $payload): string
   {
      if (is_int($payload) === false) {
         throw new InvalidArgumentException('MySQL close payload must be the statement id.');
      }

      // :
      return $this->frame(self::COM_STMT_CLOSE . pack('V', $payload), 0);
   }

   /**
    * Pack one length-encoded integer.
    *
    * @param int<0, max> $value The unsigned integer (a byte length).
    */
   private function pack (int $value): string
   {
      // ?:
      if ($value < 0xFB) {
         return chr($value);
      }

      if ($value <= 0xFFFF) {
         return "\xFC" . pack('v', $value);
      }

      if ($value <= 0xFFFFFF) {
         return "\xFD" . substr(pack('V', $value), 0, 3);
      }

      // :
      return "\xFE" . pack('P', $value);
   }
}
