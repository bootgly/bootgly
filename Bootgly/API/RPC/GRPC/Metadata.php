<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\GRPC;


use function base64_decode;
use function base64_encode;
use function count;
use function explode;
use function is_array;
use function is_string;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strpos;
use function strspn;
use function trim;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;


/**
 * Multi-value gRPC metadata container for custom HTTP/2 headers and trailers.
 *
 * Enforces gRPC over HTTP/2 key grammar (`[0-9a-z_.-]+`, rejecting `:`
 * pseudo-headers and user-supplied reserved `grpc-*` keys), printable US-ASCII
 * values (`0x20`–`0x7E`, no leading/trailing spaces) for ASCII keys, and raw
 * binary storage with strict RFC 4648 base64 wire encoding/decoding for `-bin`
 * keys.
 *
 * Uses `Redactable` + `#[Secret]` on its backing entry table and
 * `#[SensitiveParameter]` on value-bearing methods so debug dumps and stack
 * traces never leak authorization tokens, cookies, API keys or `-bin` secrets.
 */
final class Metadata
{
   use Redactable;


   /** Allowed gRPC metadata header-name characters (`[0-9a-z_.-]`). */
   private const string KEY_CHARS = '0123456789abcdefghijklmnopqrstuvwxyz_.-';
   /** Printable US-ASCII characters (`0x20`–`0x7E`) permitted in ASCII metadata values. */
   private const string ASCII_CHARS = ' !"#$%&\'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~';
   /** Standard RFC 4648 base64 alphabet plus `=` padding. */
   private const string BASE64_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/=';
   /** Canonical final base64 characters when unpadded length mod 4 === 2 (4 trailing zero bits). */
   private const string BASE64_TAIL_2 = 'AQgw';
   /** Canonical final base64 characters when unpadded length mod 4 === 3 (2 trailing zero bits). */
   private const string BASE64_TAIL_3 = 'AEIMQUYcgkosw048';

   // * Data
   /**
    * Decoded metadata entries keyed by validated lowercase header name.
    *
    * @var array<string,array<int,string>>
    */
   #[Secret]
   private array $entries = [];

   // * Metadata
   /** Number of distinct metadata keys stored. */
   public int $count {
      get => count($this->entries);
   }
   /** Whether this metadata container holds no entries. */
   public bool $empty {
      get => $this->entries === [];
   }


   /**
    * @param array<int|string,mixed> $entries Initial decoded entries (`key => value` or `key => [value, ...]`).
    *
    * @throws InvalidArgumentException When any key or value violates gRPC metadata rules.
    */
   public function __construct (#[SensitiveParameter] array $entries = [])
   {
      // @@
      foreach ($entries as $key => $value) {
         // ! PHP coerces all-decimal string keys (`'123'`) to `int`; restore string form
         $name = (string) $key;

         if (is_string($value)) {
            $this->add($name, $value);
            continue;
         }

         if (is_array($value) === false || $value === []) {
            throw new InvalidArgumentException("gRPC metadata value for '{$name}' must be a string or non-empty list of strings.");
         }

         foreach ($value as $item) {
            if (is_string($item) === false) {
               throw new InvalidArgumentException("gRPC metadata value for '{$name}' must contain only strings.");
            }

            $this->add($name, $item);
         }
      }
   }

   /**
    * Append a decoded value under a metadata key, preserving existing values.
    *
    * @param string $key Lowercase metadata key (`[0-9a-z_.-]+`, never `:` or `grpc-*`).
    * @param string $value Printable ASCII value, or raw binary bytes when `$key` ends with `-bin`.
    *
    * @return static
    *
    * @throws InvalidArgumentException When `$key` or `$value` is invalid.
    */
   public function add (string $key, #[SensitiveParameter] string $value): static
   {
      self::validate($key, false);

      if (str_ends_with($key, '-bin') === false) {
         self::check($key, $value);
      }

      $this->entries[$key][] = $value;

      // :
      return $this;
   }

   /**
    * Replace all values for a metadata key with a single decoded value.
    *
    * @param string $key Lowercase metadata key (`[0-9a-z_.-]+`, never `:` or `grpc-*`).
    * @param string $value Printable ASCII value, or raw binary bytes when `$key` ends with `-bin`.
    *
    * @return static
    *
    * @throws InvalidArgumentException When `$key` or `$value` is invalid.
    */
   public function set (string $key, #[SensitiveParameter] string $value): static
   {
      self::validate($key, false);

      if (str_ends_with($key, '-bin') === false) {
         self::check($key, $value);
      }

      $this->entries[$key] = [$value];

      // :
      return $this;
   }

   /**
    * Return the first decoded value stored under `$key`, or `null` when absent.
    *
    * @param string $key Metadata key.
    *
    * @return null|string
    */
   public function get (string $key): null|string
   {
      // :
      return $this->entries[$key][0] ?? null;
   }

   /**
    * Return all decoded metadata entries, or the list of decoded values for one
    * specific key.
    *
    * @param null|string $key Specific metadata key, or `null` for the complete map.
    *
    * @return ($key is null ? array<string,array<int,string>> : array<int,string>)
    */
   public function all (null|string $key = null): array
   {
      // ?:
      if ($key !== null) {
         return $this->entries[$key] ?? [];
      }

      // :
      return $this->entries;
   }

   /**
    * Delete all values stored under `$key`.
    *
    * @param string $key Metadata key.
    *
    * @return static
    */
   public function delete (string $key): static
   {
      unset($this->entries[$key]);

      // :
      return $this;
   }

   /**
    * Export all metadata entries as wire-ready HTTP/2 headers.
    *
    * Binary (`-bin`) entries are emitted as canonical unpadded RFC 4648 base64
    * per the gRPC over HTTP/2 specification. Single-value keys export as
    * `string`; multi-value keys export as `array<int,string>`.
    *
    * @return array<string,string|array<int,string>>
    */
   public function export (): array
   {
      // ? Fast path for empty metadata
      if ($this->entries === []) {
         return [];
      }

      $headers = [];
      // @@
      foreach ($this->entries as $key => $values) {
         $name = (string) $key;
         if (str_ends_with($name, '-bin')) {
            if (count($values) === 1) {
               $headers[$name] = rtrim(base64_encode($values[0]), '=');
               continue;
            }

            $encoded = [];
            foreach ($values as $value) {
               $encoded[] = rtrim(base64_encode($value), '=');
            }
            $headers[$name] = $encoded;
            continue;
         }

         $headers[$name] = count($values) === 1 ? $values[0] : $values;
      }

      // :
      return $headers;
   }

   /**
    * Decode wire HTTP/2 headers into a validated `Metadata` instance.
    *
    * Accepts both padded and unpadded base64 (and comma-concatenated proxy
    * values) on `-bin` keys while strictly rejecting malformed characters,
    * illegal padding and non-canonical trailing bits.
    *
    * @param array<int|string,mixed> $headers Wire header map (`string => string|array<int,string>`).
    * @param bool $reserved Whether to allow reserved `grpc-*` wire headers (default `false`).
    *
    * @return self
    *
    * @throws InvalidArgumentException When any wire key, ASCII value or `-bin` base64 payload is invalid.
    */
   public static function import (
      #[SensitiveParameter] array $headers,
      bool $reserved = false,
   ): self
   {
      $Metadata = new self;
      if ($headers === []) {
         return $Metadata;
      }

      // @@
      foreach ($headers as $key => $rawValues) {
         // ! PHP coerces all-decimal string keys (`'123'`) to `int`; restore string form
         $name = (string) $key;

         self::validate($name, $reserved);
         $binary = str_ends_with($name, '-bin');

         // ? Fast path for single string wire headers (zero wrapper array allocation)
         if (is_string($rawValues)) {
            if ($binary === false) {
               self::check($name, $rawValues);
               $Metadata->entries[$name][] = $rawValues;
               continue;
            }

            if (str_contains($rawValues, ',')) {
               foreach (explode(',', $rawValues) as $segment) {
                  $trimmed = trim($segment, " \t");
                  if ($trimmed === '') {
                     throw new InvalidArgumentException("Empty comma-delimited element in binary gRPC metadata '{$name}'.");
                  }

                  $Metadata->entries[$name][] = self::decode($name, $trimmed);
               }
               continue;
            }

            $Metadata->entries[$name][] = self::decode($name, $rawValues);
            continue;
         }

         if (is_array($rawValues) === false || $rawValues === []) {
            throw new InvalidArgumentException("Wire gRPC metadata value for '{$name}' must be a string or non-empty list of strings.");
         }

         foreach ($rawValues as $raw) {
            if (is_string($raw) === false) {
               throw new InvalidArgumentException("Wire gRPC metadata value for '{$name}' must contain only strings.");
            }

            if ($binary === false) {
               self::check($name, $raw);
               $Metadata->entries[$name][] = $raw;
               continue;
            }

            // @ Per gRPC HTTP/2 spec, proxies may join multiple `-bin` values with `,`
            if (str_contains($raw, ',')) {
               foreach (explode(',', $raw) as $segment) {
                  $trimmed = trim($segment, " \t");
                  if ($trimmed === '') {
                     throw new InvalidArgumentException("Empty comma-delimited element in binary gRPC metadata '{$name}'.");
                  }

                  $Metadata->entries[$name][] = self::decode($name, $trimmed);
               }
               continue;
            }

            $Metadata->entries[$name][] = self::decode($name, $raw);
         }
      }

      // :
      return $Metadata;
   }

   /**
    * Validate a gRPC metadata key against `[0-9a-z_.-]+` and reservation rules.
    *
    * @throws InvalidArgumentException When `$key` is empty, has illegal characters, starts with `:` or uses a reserved `grpc-*` name.
    */
   private static function validate (string $key, bool $reserved): void
   {
      if ($key === '') {
         throw new InvalidArgumentException('gRPC metadata key cannot be empty.');
      }
      if ($key[0] === ':') {
         throw new InvalidArgumentException("HTTP/2 pseudo-header '{$key}' is forbidden in gRPC metadata.");
      }
      if (strspn($key, self::KEY_CHARS) !== strlen($key)) {
         throw new InvalidArgumentException("Invalid gRPC metadata key '{$key}': only lowercase ASCII [0-9a-z_.-] is permitted.");
      }
      if ($reserved === false && str_starts_with($key, 'grpc-')) {
         throw new InvalidArgumentException("Reserved gRPC metadata key '{$key}' is forbidden in application metadata.");
      }
   }

   /**
    * Validate an ASCII metadata value (`0x20`–`0x7E`, no leading/trailing spaces).
    *
    * @throws InvalidArgumentException When `$value` contains invalid bytes or leading/trailing spaces.
    */
   private static function check (string $key, #[SensitiveParameter] string $value): void
   {
      $length = strlen($value);
      if ($length === 0) {
         return;
      }

      if ($value[0] === ' ' || $value[$length - 1] === ' ') {
         throw new InvalidArgumentException("ASCII gRPC metadata value for '{$key}' must not have leading or trailing spaces.");
      }
      if (strspn($value, self::ASCII_CHARS) !== $length) {
         throw new InvalidArgumentException("ASCII gRPC metadata value for '{$key}' must contain only printable US-ASCII (0x20-0x7E).");
      }
   }

   /**
    * Strictly decode a single padded or unpadded RFC 4648 base64 `-bin` value.
    *
    * @throws InvalidArgumentException When `$encoded` contains invalid characters, illegal padding or non-canonical trailing bits.
    */
   private static function decode (string $key, #[SensitiveParameter] string $encoded): string
   {
      $length = strlen($encoded);
      if ($length === 0) {
         return '';
      }

      // ? Reject non-base64 characters (whitespace, control chars, URL-safe alphabet)
      if (strspn($encoded, self::BASE64_CHARS) !== $length) {
         throw new InvalidArgumentException("Invalid base64 character in binary gRPC metadata '{$key}'.");
      }

      $padPos = strpos($encoded, '=');
      if ($padPos !== false) {
         // ? Padded base64 must be a multiple of 4 with 1 or 2 trailing `=` only
         if (
            ($length & 3) !== 0
            || $padPos < $length - 2
            || ($padPos === $length - 2 && $encoded[$length - 1] !== '=')
         ) {
            throw new InvalidArgumentException("Invalid base64 padding in binary gRPC metadata '{$key}'.");
         }

         $padded = $encoded;
         $unpaddedLength = $padPos;
      }
      else {
         $rem = $length & 3;
         if ($rem === 1) {
            throw new InvalidArgumentException("Invalid base64 length in binary gRPC metadata '{$key}'.");
         }

         $padded = match ($rem) {
            2 => "{$encoded}==",
            3 => "{$encoded}=",
            default => $encoded,
         };
         $unpaddedLength = $length;
      }

      // ? Enforce canonical zero trailing bits per RFC 4648 §3.5 in O(1)
      $uRem = $unpaddedLength & 3;
      if (
         ($uRem === 2 && str_contains(self::BASE64_TAIL_2, $encoded[$unpaddedLength - 1]) === false)
         || ($uRem === 3 && str_contains(self::BASE64_TAIL_3, $encoded[$unpaddedLength - 1]) === false)
      ) {
         throw new InvalidArgumentException("Non-canonical base64 bits in binary gRPC metadata '{$key}'.");
      }

      $decoded = base64_decode($padded, true);
      if ($decoded === false) {
         throw new InvalidArgumentException("Malformed base64 payload in binary gRPC metadata '{$key}'.");
      }

      // :
      return $decoded;
   }
}
