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


use function count;
use function implode;
use function is_array;
use function is_string;
use function rawurldecode;
use function str_contains;
use function strlen;
use function strspn;
use function strtolower;
use function strtr;
use function substr;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;


/**
 * Canonical gRPC status outcome and exception carrying a `Codes` status,
 * human-readable detail message and optional trailing `Metadata`.
 *
 * Implements the official gRPC over HTTP/2 `grpc-message` percent-encoding
 * (`Status::encode()` / `Status::decode()`) — percent-encoding leading and
 * trailing spaces (`%20`) to guarantee RFC 9113 §8.2.1 field-value validity —
 * and trailer serialization (`export()` / `Status::import()`).
 */
final class Status extends RuntimeException
{
   /** Printable US-ASCII (`0x20`–`0x7E`) excluding `%` (`0x25`). */
   private const string SAFE_CHARS = ' !"#$&\'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~';
   /**
    * Byte-to-`%XX` lookup table for all non-safe gRPC `grpc-message` bytes
    * (`0x00`–`0x1F`, `%` `0x25`, and `0x7F`–`0xFF`).
    *
    * @var array<string,string>
    */
   private const array ENCODE_MAP = [
      "\x00" => '%00', "\x01" => '%01', "\x02" => '%02', "\x03" => '%03',
      "\x04" => '%04', "\x05" => '%05', "\x06" => '%06', "\x07" => '%07',
      "\x08" => '%08', "\x09" => '%09', "\x0A" => '%0A', "\x0B" => '%0B',
      "\x0C" => '%0C', "\x0D" => '%0D', "\x0E" => '%0E', "\x0F" => '%0F',
      "\x10" => '%10', "\x11" => '%11', "\x12" => '%12', "\x13" => '%13',
      "\x14" => '%14', "\x15" => '%15', "\x16" => '%16', "\x17" => '%17',
      "\x18" => '%18', "\x19" => '%19', "\x1A" => '%1A', "\x1B" => '%1B',
      "\x1C" => '%1C', "\x1D" => '%1D', "\x1E" => '%1E', "\x1F" => '%1F',
      '%'    => '%25',
      "\x7F" => '%7F', "\x80" => '%80', "\x81" => '%81', "\x82" => '%82',
      "\x83" => '%83', "\x84" => '%84', "\x85" => '%85', "\x86" => '%86',
      "\x87" => '%87', "\x88" => '%88', "\x89" => '%89', "\x8A" => '%8A',
      "\x8B" => '%8B', "\x8C" => '%8C', "\x8D" => '%8D', "\x8E" => '%8E',
      "\x8F" => '%8F', "\x90" => '%90', "\x91" => '%91', "\x92" => '%92',
      "\x93" => '%93', "\x94" => '%94', "\x95" => '%95', "\x96" => '%96',
      "\x97" => '%97', "\x98" => '%98', "\x99" => '%99', "\x9A" => '%9A',
      "\x9B" => '%9B', "\x9C" => '%9C', "\x9D" => '%9D', "\x9E" => '%9E',
      "\x9F" => '%9F', "\xA0" => '%A0', "\xA1" => '%A1', "\xA2" => '%A2',
      "\xA3" => '%A3', "\xA4" => '%A4', "\xA5" => '%A5', "\xA6" => '%A6',
      "\xA7" => '%A7', "\xA8" => '%A8', "\xA9" => '%A9', "\xAA" => '%AA',
      "\xAB" => '%AB', "\xAC" => '%AC', "\xAD" => '%AD', "\xAE" => '%AE',
      "\xAF" => '%AF', "\xB0" => '%B0', "\xB1" => '%B1', "\xB2" => '%B2',
      "\xB3" => '%B3', "\xB4" => '%B4', "\xB5" => '%B5', "\xB6" => '%B6',
      "\xB7" => '%B7', "\xB8" => '%B8', "\xB9" => '%B9', "\xBA" => '%BA',
      "\xBB" => '%BB', "\xBC" => '%BC', "\xBD" => '%BD', "\xBE" => '%BE',
      "\xBF" => '%BF', "\xC0" => '%C0', "\xC1" => '%C1', "\xC2" => '%C2',
      "\xC3" => '%C3', "\xC4" => '%C4', "\xC5" => '%C5', "\xC6" => '%C6',
      "\xC7" => '%C7', "\xC8" => '%C8', "\xC9" => '%C9', "\xCA" => '%CA',
      "\xCB" => '%CB', "\xCC" => '%CC', "\xCD" => '%CD', "\xCE" => '%CE',
      "\xCF" => '%CF', "\xD0" => '%D0', "\xD1" => '%D1', "\xD2" => '%D2',
      "\xD3" => '%D3', "\xD4" => '%D4', "\xD5" => '%D5', "\xD6" => '%D6',
      "\xD7" => '%D7', "\xD8" => '%D8', "\xD9" => '%D9', "\xDA" => '%DA',
      "\xDB" => '%DB', "\xDC" => '%DC', "\xDD" => '%DD', "\xDE" => '%DE',
      "\xDF" => '%DF', "\xE0" => '%E0', "\xE1" => '%E1', "\xE2" => '%E2',
      "\xE3" => '%E3', "\xE4" => '%E4', "\xE5" => '%E5', "\xE6" => '%E6',
      "\xE7" => '%E7', "\xE8" => '%E8', "\xE9" => '%E9', "\xEA" => '%EA',
      "\xEB" => '%EB', "\xEC" => '%EC', "\xED" => '%ED', "\xEE" => '%EE',
      "\xEF" => '%EF', "\xF0" => '%F0', "\xF1" => '%F1', "\xF2" => '%F2',
      "\xF3" => '%F3', "\xF4" => '%F4', "\xF5" => '%F5', "\xF6" => '%F6',
      "\xF7" => '%F7', "\xF8" => '%F8', "\xF9" => '%F9', "\xFA" => '%FA',
      "\xFB" => '%FB', "\xFC" => '%FC', "\xFD" => '%FD', "\xFE" => '%FE',
      "\xFF" => '%FF',
   ];

   // * Config
   /** Canonical gRPC status code (`0`–`16`). */
   public readonly Codes $Code;
   /** Unencoded status detail message (`''` when none). */
   public readonly string $detail;
   /** Trailing custom metadata attached to this status. */
   public readonly Metadata $Trailers;


   /**
    * @param Codes $Code Canonical gRPC status code.
    * @param string $detail Optional human-readable detail message.
    * @param null|Metadata $Trailers Optional trailing custom metadata.
    * @param null|Throwable $Previous Optional underlying cause.
    */
   public function __construct (
      Codes $Code = Codes::Ok,
      string $detail = '',
      null|Metadata $Trailers = null,
      null|Throwable $Previous = null,
   )
   {
      // * Config
      $this->Code = $Code;
      $this->detail = $detail;
      $this->Trailers = $Trailers ?? new Metadata;

      parent::__construct(
         $detail !== '' ? $detail : $Code->name,
         $Code->value,
         $Previous,
      );
   }

   /**
    * Percent-encode a `grpc-message` string per the gRPC over HTTP/2 spec and
    * RFC 9113 §8.2.1.
    *
    * Printable US-ASCII bytes (`0x20`–`0x7E`) except `%` (`0x25`) pass through
    * verbatim, except leading and trailing spaces (`0x20`) which are encoded as
    * `%20` so the wire header never carries illegal outer HTTP/2 whitespace.
    * All other bytes (including `%`, control characters and UTF-8 multi-byte
    * sequences) are encoded as uppercase `%XX`.
    *
    * @param string $message Unencoded UTF-8 or raw status message.
    *
    * @return string Wire-safe `grpc-message` header value.
    */
   public static function encode (string $message): string
   {
      $length = strlen($message);
      // ? Zero-allocation fast path when safe ASCII has no leading/trailing space
      if (
         $length === 0
         || (
            $message[0] !== ' '
            && $message[$length - 1] !== ' '
            && strspn($message, self::SAFE_CHARS) === $length
         )
      ) {
         return $message;
      }

      // @ Single-pass C-level translation for controls, % and non-ASCII bytes
      $encoded = strtr($message, self::ENCODE_MAP);
      $encodedLength = strlen($encoded);
      if ($encodedLength === 1) {
         return $encoded === ' ' ? '%20' : $encoded;
      }

      // @ Escape outer ASCII spaces so the value obeys RFC 9113 §8.2.1
      if ($encoded[0] === ' ') {
         $tail = substr($encoded, 1);
         $encoded = "%20{$tail}";
         $encodedLength += 2;
      }
      if ($encoded[$encodedLength - 1] === ' ') {
         $head = substr($encoded, 0, -1);
         $encoded = "{$head}%20";
      }

      // :
      return $encoded;
   }

   /**
    * Decode a percent-encoded `grpc-message` wire value per the gRPC spec.
    *
    * Decodes valid `%XX` hexadecimal escapes (case-insensitively), preserves
    * literal `+`, and preserves any truncated or malformed `%` sequence
    * verbatim without throwing.
    *
    * @param string $encoded Wire `grpc-message` header value.
    *
    * @return string Decoded status message.
    */
   public static function decode (string $encoded): string
   {
      // ? Zero-allocation fast path when no escape prefix appears
      if ($encoded === '' || str_contains($encoded, '%') === false) {
         return $encoded;
      }

      // :
      return rawurldecode($encoded);
   }

   /**
    * Export gRPC response trailers (`grpc-status`, optional `grpc-message`, and
    * any trailing custom metadata).
    *
    * @return array<string,string|array<int,string>>
    */
   public function export (): array
   {
      // ? Hot-path fast return for `OK` with no message or custom trailers
      if ($this->Code === Codes::Ok && $this->detail === '' && $this->Trailers->empty) {
         return ['grpc-status' => '0'];
      }

      $trailers = ['grpc-status' => (string) $this->Code->value];
      if ($this->detail !== '') {
         $trailers['grpc-message'] = self::encode($this->detail);
      }

      if ($this->Trailers->empty === false) {
         // ! Status headers always take precedence over any imported metadata
         $exported = $this->Trailers->export();
         unset($exported['grpc-status'], $exported['grpc-message']);
         $trailers += $exported;
      }

      // :
      return $trailers;
   }

   /**
    * Decode a `Status` from wire HTTP/2 trailers (or Trailers-Only / proxy
    * fallback headers), falling back to `Codes::map($httpStatus)` when
    * `grpc-status` is absent.
    *
    * Normalizes header names to lowercase, joins multi-value `grpc-message`
    * entries, and ignores non-gRPC or malformed proxy headers during non-200
    * HTTP fallback.
    *
    * @param array<int|string,mixed> $trailers Wire header/trailer map.
    * @param int $httpStatus HTTP response status code for fallback mapping.
    *
    * @return self
    */
   public static function import (
      #[SensitiveParameter] array $trailers,
      int $httpStatus = 200,
   ): self
   {
      /** @var array<int,mixed> $rawStatuses */
      $rawStatuses = [];
      /** @var array<int,string> $messages */
      $messages = [];
      /** @var array<string,mixed> $custom */
      $custom = [];

      // @@ Normalize keys and separate status headers from custom trailing metadata
      foreach ($trailers as $key => $value) {
         $name = (string) $key;
         if ($name === '' || $name[0] === ':') {
            continue;
         }

         $lower = strtolower($name);
         if ($lower === 'grpc-status') {
            if (is_array($value)) {
               foreach ($value as $item) {
                  $rawStatuses[] = $item;
               }
            }
            else {
               $rawStatuses[] = $value;
            }
            continue;
         }
         if ($lower === 'grpc-message') {
            if (is_string($value)) {
               $messages[] = self::decode($value);
            }
            else if (is_array($value)) {
               foreach ($value as $item) {
                  if (is_string($item)) {
                     $messages[] = self::decode($item);
                  }
               }
            }
            continue;
         }

         if (isSet($custom[$lower]) === false) {
            $custom[$lower] = $value;
         }
         else {
            $existing = is_array($custom[$lower]) ? $custom[$lower] : [$custom[$lower]];
            if (is_array($value)) {
               foreach ($value as $item) {
                  $existing[] = $item;
               }
            }
            else {
               $existing[] = $value;
            }
            $custom[$lower] = $existing;
         }
      }

      $detail = $messages !== [] ? implode(', ', $messages) : '';
      $hasStatus = $rawStatuses !== [];

      // ! Resolve gRPC status code
      if ($hasStatus === false) {
         $Code = Codes::map($httpStatus);
      }
      else {
         $statusString = count($rawStatuses) === 1 && is_string($rawStatuses[0])
            ? $rawStatuses[0]
            : null;
         $Parsed = $statusString !== null ? Codes::parse($statusString) : null;
         if ($Parsed !== null) {
            $Code = $Parsed;
         }
         else {
            $Code = Codes::Unknown;
            if ($detail === '') {
               $detail = 'Invalid grpc-status header value.';
            }
         }
      }

      // @ Import custom trailing metadata (tolerant of proxy headers on non-200 HTTP fallback)
      if ($custom === []) {
         $Metadata = new Metadata;
      }
      else if ($hasStatus === false && $httpStatus !== 200) {
         $safe = [];
         foreach ($custom as $headerKey => $headerValue) {
            try {
               Metadata::import([$headerKey => $headerValue], reserved: true);
               $safe[$headerKey] = $headerValue;
            }
            catch (InvalidArgumentException) {
               // Skip non-gRPC / invalid HTTP proxy headers on HTTP fallback
            }
         }

         $Metadata = $safe !== []
            ? Metadata::import($safe, reserved: true)
            : new Metadata;
      }
      else {
         $Metadata = Metadata::import($custom, reserved: true);
      }

      // :
      return new self($Code, $detail, $Metadata);
   }
}
