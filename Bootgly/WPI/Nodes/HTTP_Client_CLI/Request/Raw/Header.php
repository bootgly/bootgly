<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Raw;


use function implode;
use function is_array;
use function is_string;
use function strcspn;
use function strlen;
use function strspn;
use function strtolower;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\WPI\Modules\HTTP;


/**
 * The header fields of an HTTP client request and their raw block.
 *
 * A debug dump never shows the credential fields (`HTTP::SECRET_HEADERS`)
 * nor the raw block, which carries them.
 */
class Header
{
   use Redactable;


   /**
    * `tchar` (RFC 9110 §5.6.2) — valid octets for an HTTP field-name token.
    */
   private const string TCHAR =
      "!#$%&'*+-.^_`|~"
      . '0123456789'
      . 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'
      . 'abcdefghijklmnopqrstuvwxyz';
   /**
    * Octets forbidden in an HTTP field-value (C0 controls excluding HTAB, plus DEL).
    */
   private const string CTL =
      "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0A\x0B\x0C\x0D\x0E\x0F"
      . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F"
      . "\x7F";


   // * Config
   // ...

   // * Data
   /** @var array<string,string|array<int,string>> */
   #[Secret(HTTP::SECRET_HEADERS, suffixes: ['-bin'])]
   public array $fields;
   #[Secret]
   public string $raw;

   // * Metadata
   protected bool $built;
   /** @var array<string,string> Canonical lowercase name => stored wire spelling. */
   private array $keys;
   /**
    * Copy-on-Write alias of `$fields` after the latest `Header` operation.
    * When `$fields` is untouched externally, `$fields !== $snapshot` is a single
    * O(1) HashTable pointer check (`ht1 == ht2`); any external mutation separates
    * `$fields` via PHP CoW and triggers a one-pass `reconcile()`.
    *
    * @var array<string,string|array<int,string>>
    */
   #[Secret(HTTP::SECRET_HEADERS, suffixes: ['-bin'])]
   private array $snapshot;


   public function __construct ()
   {
      // * Config
      // ...

      // * Data
      $this->fields = [];
      $this->raw = '';

      // * Metadata
      $this->built = false;
      $this->keys = [];
      $this->snapshot = [];
   }

   /**
    * Set a header field (replaces any existing value case-insensitively).
    *
    * @param string $name
    * @param string $value
    *
    * @return void
    *
    * @throws InvalidArgumentException If name or value is invalid.
    */
   public function set (string $name, #[SensitiveParameter] string $value): void
   {
      $this->validate($name, $value);
      if ($this->fields !== $this->snapshot) {
         $this->reconcile();
      }

      // ! Drop CoW alias before mutating `$fields` so PHP updates `$fields` in-place (refcount=1)
      $this->snapshot = [];

      $lower = strtolower($name);
      $existing = $this->keys[$lower] ?? null;

      if ($existing !== null && $existing !== $name) {
         unset($this->fields[$existing]);
      }

      $this->fields[$name] = $value;
      $this->keys[$lower] = $name;
      $this->snapshot = $this->fields;
      $this->built = false;
   }

   /**
    * Validate and apply a bulk header map atomically in one pass (supports
    * both single string values and non-empty lists of strings).
    *
    * @param array<string,string|array<int,string>> $headers
    *
    * @return void
    *
    * @throws InvalidArgumentException When any header name, value, or list is invalid.
    */
   public function apply (#[SensitiveParameter] array $headers): void
   {
      if ($headers === []) {
         return;
      }

      $direct = static::class === self::class;

      // ? Pass 1: validate every entry once before mutating `$this`
      if ($direct) {
         foreach ($headers as $name => $value) {
            $name = (string) $name;
            if ($name === '' || strspn($name, self::TCHAR) !== strlen($name)) {
               throw new InvalidArgumentException("Invalid header name: {$name}");
            }
            if (is_string($value)) {
               if (strcspn($value, self::CTL) !== strlen($value)) {
                  throw new InvalidArgumentException('Invalid header value: contains CR/LF or control character');
               }
               continue;
            }
            if (is_array($value) === false || $value === []) { // @phpstan-ignore function.alreadyNarrowedType, identical.alwaysFalse (runtime validation for untyped callers)
               throw new InvalidArgumentException("Invalid header value for '{$name}': expected string or non-empty list of strings.");
            }
            foreach ($value as $item) {
               if (is_string($item) === false) { // @phpstan-ignore function.alreadyNarrowedType, identical.alwaysFalse (runtime validation for untyped callers)
                  throw new InvalidArgumentException("Invalid header value for '{$name}': expected string or non-empty list of strings.");
               }
               if (strcspn($item, self::CTL) !== strlen($item)) {
                  throw new InvalidArgumentException('Invalid header value: contains CR/LF or control character');
               }
            }
         }
      }
      else {
         foreach ($headers as $name => $value) {
            $name = (string) $name;
            if (is_string($value)) {
               $this->validate($name, $value);
               continue;
            }
            if (is_array($value) === false || $value === []) { // @phpstan-ignore function.alreadyNarrowedType, identical.alwaysFalse (runtime validation for untyped callers)
               throw new InvalidArgumentException("Invalid header value for '{$name}': expected string or non-empty list of strings.");
            }
            foreach ($value as $item) {
               if (is_string($item) === false) { // @phpstan-ignore function.alreadyNarrowedType, identical.alwaysFalse (runtime validation for untyped callers)
                  throw new InvalidArgumentException("Invalid header value for '{$name}': expected string or non-empty list of strings.");
               }
               $this->validate($name, $item);
            }
         }
      }

      // @ Pass 2: reconcile once and commit directly with a single CoW snapshot update
      if ($this->fields !== $this->snapshot) {
         $this->reconcile();
      }
      $this->snapshot = [];

      foreach ($headers as $name => $value) {
         $name = (string) $name;
         $lower = strtolower($name);
         $existing = $this->keys[$lower] ?? null;
         if ($existing !== null && $existing !== $name) {
            unset($this->fields[$existing]);
         }

         if (is_array($value)) {
            $list = [];
            foreach ($value as $item) {
               $list[] = $item;
            }
            $this->fields[$name] = isset($list[1]) ? $list : $list[0];
         }
         else {
            $this->fields[$name] = $value;
         }
         $this->keys[$lower] = $name;
      }

      $this->snapshot = $this->fields;
      $this->built = false;
   }

   /**
    * Get a header field value (matched case-insensitively).
    *
    * @param string $name
    *
    * @return string|null
    */
   public function get (string $name): null|string
   {
      $key = $this->locate($name);
      if ($key === null) {
         return null;
      }

      $value = $this->fields[$key];

      if (is_array($value)) {
         return implode(', ', $value);
      }

      return (string) $value;
   }

   /**
    * Append a header field value (adds to existing matched case-insensitively or creates new).
    *
    * @param string $name
    * @param string $value
    *
    * @return void
    *
    * @throws InvalidArgumentException If name or value is invalid.
    */
   public function append (string $name, #[SensitiveParameter] string $value): void
   {
      $this->validate($name, $value);

      $existing = $this->locate($name);
      $this->snapshot = [];

      if ($existing !== null) {
         if (is_string($this->fields[$existing])) {
            $this->fields[$existing] = [$this->fields[$existing]];
         }

         $this->fields[$existing][] = $value;
      }
      else {
         $this->fields[$name] = $value;
         $this->keys[strtolower($name)] = $name;
      }

      $this->snapshot = $this->fields;
      $this->built = false;
   }

   /**
    * Remove a header field (matched case-insensitively).
    *
    * @param string $name
    *
    * @return void
    */
   public function remove (string $name): void
   {
      if ($this->fields !== $this->snapshot) {
         $this->reconcile();
      }

      $lower = strtolower($name);
      $existing = $this->keys[$lower] ?? null;

      if ($existing !== null) {
         $this->snapshot = [];
         unset($this->fields[$existing], $this->keys[$lower]);
         $this->snapshot = $this->fields;
      }

      $this->built = false;
   }

   /**
    * Locate the stored wire key matching a field name case-insensitively.
    *
    * @param string $name
    *
    * @return null|string
    */
   private function locate (string $name): null|string
   {
      if ($this->fields !== $this->snapshot) {
         $this->reconcile();
      }

      if ($this->fields === []) {
         return null;
      }
      if (isSet($this->fields[$name])) {
         return $name;
      }

      $lower = strtolower($name);

      return $this->keys[$lower] ?? null;
   }

   /**
    * Rebuild `$keys` after any external mutation separated `$fields` from `$snapshot`,
    * deduplicating any colliding differently-cased keys in `$fields`.
    *
    * @return void
    */
   private function reconcile (): void
   {
      $this->snapshot = [];
      $keys = [];

      foreach ($this->fields as $key => $_) {
         $key = (string) $key;
         $lower = strtolower($key);
         if (isSet($keys[$lower]) && $keys[$lower] !== $key) {
            unset($this->fields[$keys[$lower]]);
         }
         $keys[$lower] = $key;
      }

      $this->keys = $keys;
      $this->snapshot = $this->fields;
   }

   /**
    * Build the raw header string from fields.
    *
    * @return string
    */
   public function build (): string
   {
      if ($this->fields !== $this->snapshot) {
         $this->reconcile();
      }

      $raw = '';

      foreach ($this->fields as $name => $value) {
         if (is_array($value)) {
            foreach ($value as $v) {
               $raw .= "{$name}: {$v}\r\n";
            }
         }
         else {
            $raw .= "{$name}: {$value}\r\n";
         }
      }

      $this->raw = $raw;
      $this->built = true;

      return $raw;
   }

   /**
    * Validate header name and value against HTTP grammar (RFC 9110).
    *
    * @param string $name
    * @param string $value
    *
    * @return void
    *
    * @throws InvalidArgumentException If name or value is invalid.
    */
   public static function check (string $name, #[SensitiveParameter] string $value): void
   {
      // @ RFC 9110: token = 1*tchar
      if ($name === '' || strspn($name, self::TCHAR) !== strlen($name)) {
         throw new InvalidArgumentException("Invalid header name: {$name}");
      }

      // @ RFC 9110: field-value must not contain CR, LF, NUL or C0/DEL CTLs (HTAB allowed)
      if (strcspn($value, self::CTL) !== strlen($value)) {
         throw new InvalidArgumentException('Invalid header value: contains CR/LF or control character');
      }
   }

   /**
    * Validate header name and value against HTTP grammar.
    *
    * @param string $name
    * @param string $value
    *
    * @return void
    *
    * @throws InvalidArgumentException If name or value is invalid.
    */
   protected function validate (string $name, #[SensitiveParameter] string $value): void
   {
      // @ RFC 9110: token = 1*tchar
      if ($name === '' || strspn($name, self::TCHAR) !== strlen($name)) {
         throw new InvalidArgumentException("Invalid header name: {$name}");
      }

      // @ RFC 9110: field-value must not contain CR, LF, NUL or C0/DEL CTLs (HTAB allowed)
      if (strcspn($value, self::CTL) !== strlen($value)) {
         throw new InvalidArgumentException('Invalid header value: contains CR/LF or control character');
      }
   }
}
