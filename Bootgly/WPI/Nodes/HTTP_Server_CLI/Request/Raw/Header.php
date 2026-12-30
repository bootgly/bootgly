<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw;


use function explode;
use function implode;
use function is_array;
use function is_string;
use function strcspn;
use function strlen;
use function strpos;
use function strspn;
use function strtolower;
use function substr;
use function trim;

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\WPI\Modules\HTTP;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Frame;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Header\Cookies;


/**
 * The header of a server Request: its raw block and its field map.
 *
 * Every slot is declared with its default and there is no constructor: a
 * fresh Header reads as a cleared one (`clear()`) that was never built —
 * `raw === ''`, `length === 0` — and costs no property write (the HTTP/2
 * decoder builds one per stream).
 */
class Header
{
   use Redactable;


   // * Config
   /**
    * RFC 9110 §5.6.2 tchar set, lowercase — the alphabet of a field name
    * once it is lowercased (RFC 9110 §5.1), checked with `strspn()`.
    */
   private const string TCHAR =
      "!#$%&'*+-.^_`|~"
      . '0123456789'
      . 'abcdefghijklmnopqrstuvwxyz';
   /**
    * Raw C0 controls plus DEL — never valid in a field value (RFC 9110 §5.5);
    * HTAB is excluded, as both request decoders exclude it.
    */
   private const string CTL =
      "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0A\x0B\x0C\x0D\x0E\x0F"
      . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F"
      . "\x7F";

   // * Data
   /**
    * The ledger token of the deferred request snapshot this head belongs to
    * (`Request::capture()`): the cookie jar built from this head is handed
    * it, so the cookies the deferred work parses are charged to the
    * snapshot. Kept here, and not on a jar built only to carry it, so a
    * deferral that never reads a cookie builds no jar. `null` on any other
    * head, and once the head is cleared (`clear()`), re-assumed (`assume()`)
    * or its snapshot cleaned (`revoke()`).
    */
   public null|Bodies $Bodies = null;
   // ! `final`: `Request::assume()` resets this via `unset()` on every reused
   //   request — final guarantees no subclass hook can observe that unset.
   protected final Cookies $Cookies;

   /**
    * Plain protected property (was a public get-hook): internal readers on
    * the cache-hit path (`assume()`, `get()`, …) access the backing store
    * directly — no hook frame per request (the hook cost ~2.2% of worker
    * CPU). External reads (`$Header->fields`) fall back to `__get`, which
    * keeps the lazy `build()` semantics.
    *
    * A debug dump masks the credential fields (`HTTP::SECRET_HEADERS`).
    *
    * @var array<string, string|array<int,string>>
    */
   #[Secret(HTTP::SECRET_HEADERS, suffixes: ['-bin'])]
   protected array $fields = [];
   // ! `protected(set)` (not readonly): the per-connection Request reuse
   //   (`Request::assume()`) re-populates these on every served request —
   //   readonly would pin the first request's head forever. External
   //   immutability is preserved by the asymmetric visibility.
   /**
    * The raw header block, as received — masked whole in a debug dump: it
    * carries the credential fields too. An HTTP/2 head has none (HPACK
    * carries no raw block): `''`.
    */
   #[Secret]
   public protected(set) string $raw = '';

   // * Metadata
   //   Monotonic flag flipped once a `Cookies` jar is instantiated or external
   //   `adopt()` is called so hot HTTP/1.1 paths skip extra Header clears
   //   while only trusted string-only parser fields exist.
   private static bool $objects = false;
   /**
    * The length of `raw` in bytes — `0` on HTTP/2, which keeps no raw block.
    */
   public protected(set) null|int|false $length = 0;
   protected bool $built = false;


   /**
    * A copy (a cloned or captured Request) parses its own cookies: the lazily
    * created `Cookies` reads the Header it was bound to, and that is still the
    * live one — which the connection's next request re-defines. A copy is
    * charged to no ledger until `Request::capture()` hands it one.
    */
   public function __clone ()
   {
      if (isSet($this->Cookies)) {
         unset($this->Cookies);
      }
      if ($this->Bodies !== null) {
         $this->Bodies = null;
      }
   }
   public function __get (string $name): mixed
   {
      switch ($name) {
         case 'Cookies':
            if (isSet($this->Cookies) === false) {
               // ! A deferred snapshot's jar is charged what it parses
               $Cookies = new Cookies($this);
               $Cookies->Bodies = $this->Bodies;
               $this->Cookies = $Cookies;
               if (self::$objects === false) {
                  self::$objects = true;
               }
            }

            return $this->Cookies;

         // * Config
         // ..

         // * Data
         // public $raw (readonly)
         case 'fields':
            if ($this->built === false) {
               $this->build();
            }

            return $this->fields;

         // * Metadata
         // public length (readonly)
      }

      return null;
   }

   /**
    * Measure the allocator footprint of this header's raw block and parsed
    * field map (`Frame::weigh()`), building the map first if lazy.
    */
   public function weigh (): int
   {
      if ($this->built === false) {
         $this->build();
      }

      return Frame::weigh($this->raw, $this->fields);
   }

   public function define (string $raw): void
   {
      // * Data
      $this->raw = $raw;
      // * Metadata
      $this->length = strlen($raw);
   }

   /**
    * Assume the decoded head of a cached template Header.
    *
    * Used by `Request::assume()` on the per-connection cache-hit path:
    * overwrites every decode-derived member of this (reused) instance with the
    * template's, so no state from the previous request on this connection can
    * survive. Array/string assignments are COW — the template stays untouched
    * by later mutations on this instance.
    */
   public function assume (self $Template): void
   {
      // ! Drop any previous request's Cookies / Bodies / adopted fields
      //   BEFORE installing Tenant B's fields/raw so a destructor on Cookies
      //   or fields cannot observe Tenant B's credentials or resurrect a stale
      //   Cookies jar (SEC-R2-2 / SEC-R3-3).
      if ($this->Bodies !== null) {
         $this->Bodies = null;
      }
      // @phpstan-ignore notIdentical.alwaysFalse (Bodies destructor may re-arm Header->Bodies)
      if (self::$objects || $this->Bodies !== null || $this::class !== self::class) {
         $rounds = 0;
         do {
            $this->raw = '';
            $this->length = 0;
            $this->built = false;
            $this->clear();
            $dirty = $this->fields !== []
               || isSet($this->Cookies)
               || $this->Bodies !== null
               || $this->raw !== ''
               || $this->built;
         }
         while ($dirty && ++$rounds < 8);

         if ($dirty) {
            if (isSet($this->Cookies)) {
               Throwables::quarantine($this->Cookies);
               unset($this->Cookies);
            }
            if ($this->Bodies !== null) {
               Throwables::quarantine($this->Bodies);
               $this->Bodies = null;
            }
            if ($this->fields !== []) {
               Throwables::quarantine($this->fields);
               $this->fields = [];
            }
            $this->raw = '';
            $this->length = 0;
            $this->built = false;
         }
      }

      // * Data
      // ? Decoder_ templates are always adopted at parse time (built=true);
      //   this guard only fires for hand-made templates (tests, future uses).
      if ($Template->built === false) {
         $Template->build();
      }
      $this->fields = $Template->fields;
      $this->raw = $Template->raw;

      // * Metadata
      $this->length = $Template->length;
      $this->built = true;
   }

   /**
    * Clear the head this Header holds — its raw block, its field map and the
    * cookies parsed from it — once the response no longer needs it. A jar
    * built after it is charged to no ledger.
    *
    * !! KEEP THIS STRAIGHT-LINE — it runs at the end of every response cycle
    *   that owns its head (see `Request::shed()`).
    */
   final public function clear (): void
   {
      $this->fields = [];
      $this->raw = '';
      $this->length = 0;
      $this->built = false;
      unset($this->Cookies);
      $this->Bodies = null;
   }

   /**
    * Adopt a pre-parsed `$fields` map (already lowercased per RFC 9110 §5.1)
    * produced by `Request\Frame::parse()`. Skips the lazy `build()` reparse —
    * the centralized framing parser is the single source of truth.
    *
    * @param array<string, string|array<int,string>> $fields
    */
   public function adopt (array $fields): void
   {
      // ! Converge and drop any previous Cookies / Bodies / fields BEFORE
      //   installing incoming fields so a displaced destructor cannot observe
      //   Tenant B's head or resurrect a stale Cookies jar, while preserving
      //   `$this->raw`/`$this->length` on fresh unbuilt `define() + adopt()`
      //   callers (SEC-R2-2 / SEC-R3-3 / CORR-R4-2).
      if ($this->built || $this->fields !== [] || isSet($this->Cookies) || $this->Bodies !== null) {
         $raw = $this->raw;
         $length = $this->length;
         $rounds = 0;
         do {
            $this->raw = '';
            $this->length = 0;
            $this->built = false;
            $this->clear();
            $dirty = $this->fields !== []
               || isSet($this->Cookies)
               || $this->Bodies !== null
               || $this->raw !== ''
               || $this->built;
         }
         while ($dirty && ++$rounds < 8);

         if ($dirty) {
            if (isSet($this->Cookies)) {
               Throwables::quarantine($this->Cookies);
               unset($this->Cookies);
            }
            if ($this->Bodies !== null) {
               Throwables::quarantine($this->Bodies);
               $this->Bodies = null;
            }
            if ($this->fields !== []) {
               Throwables::quarantine($this->fields);
               $this->fields = [];
            }
            $this->raw = '';
            $this->length = 0;
            $this->built = false;
         }
         else {
            $this->raw = $raw;
            $this->length = $length;
         }
      }

      if (self::$objects === false) {
         self::$objects = true;
      }

      $this->fields = $fields;
      $this->built = true;
   }

      /**
    * Get a field from the Request Header
    *
    * @param string $name 
    *
    * @return string|null
    */
   public function get (string $name): null|string
   {
      if ($this->built === false) {
         $this->build();
      }

      // ! Field names were normalized to lowercase at parse time (RFC 9110 §5.1).
      $key = strtolower($name);
      $value = $this->fields[$key] ?? null;

      if ($value === null) {
         return null;
      }

      if (is_array($value)) {
         $normalized = [];
         foreach ($value as $entry) {
            $entryString = (string) $entry;
            if ($entryString === '') {
               continue;
            }

            $normalized[] = $entryString;
         }

         if ($normalized === []) {
            return null;
         }

         $glue = $key === 'cookie' ? '; ' : ', ';

         return implode($glue, $normalized);
      }

      $stringValue = (string) $value;

      return $stringValue === '' ? null : $stringValue;
   }

   /**
    * Append a field to the Request Header, unless one of that name is
    * already there: `get()` and the Request's `headers` see it.
    *
    * A field neither request decoder would accept is refused: a name that
    * is not an RFC 9110 token, or a value carrying a control character
    * other than HTAB (CR and LF included) — so an appended field can never
    * add a line of its own to the Request's `raw`.
    *
    * The raw header block (`raw`) is left as it was, so the Request's `raw`
    * shows the appended field on HTTP/2 only — HTTP/2 keeps no raw block and
    * builds the Request's `raw` from the current fields.
    *
    * @param string $name Field name (any letter case)
    * @param string $value Field value
    *
    * @return bool Whether the field was appended: `false` when one of that
    *   name is already there, or when the name or the value is invalid.
    */
   public function append (string $name, string $value): bool
   {
      if ($this->built === false) {
         $this->build();
      }

      $key = strtolower($name);

      // ? Not a field either decoder would accept
      if (
         $key === ''
         || strspn($key, self::TCHAR) !== strlen($key)
         || strcspn($value, self::CTL) !== strlen($value)
      ) {
         return false;
      }

      if ( isSet($this->fields[$key]) ) {
         return false;
      }

      $this->fields[$key] = $value;
      // ? The cookies arrive with this field: drop a memo parsed without it
      if ($key === 'cookie') {
         $this->reset();
      }

      return true;
   }

   /**
    * Remove a field from the Request Header: `get()` and the Request's
    * `headers` no longer see it.
    *
    * The parsed cookies are kept — and what a deferred snapshot was charged
    * for them with it — unless the field removed is `Cookie` itself: then
    * they are dropped, while their charge stays on the snapshot until it is
    * cleaned (a later parse is charged on top). The raw header block
    * (`raw`) is left as it was, and so is every value the Request already
    * parsed from the field (its Bearer `token`, its Basic credentials): the
    * Request's `raw` still shows the field on HTTP/1, while on HTTP/2 —
    * which keeps no raw block and builds the Request's `raw` from the
    * current fields — it is absent.
    *
    * @param string $name Field name (any letter case)
    *
    * @return bool Whether the field was present.
    */
   public function remove (string $name): bool
   {
      if ($this->built === false) {
         $this->build();
      }

      $key = strtolower($name);

      if ( isSet($this->fields[$key]) === false ) {
         return false;
      }

      unset($this->fields[$key]);
      // ? The cookies were parsed from this field: drop the stale memo
      if ($key === 'cookie') {
         $this->reset();
      }

      return true;
   }

   /**
    * Revoke the ledger token a deferred snapshot handed this head
    * (`Request::capture()`), once the snapshot is cleaned
    * (`Request::clean()`): no cookie parse is charged to it any more.
    *
    * The cookie jar charged to it is dropped too — even one still held
    * elsewhere charges it nothing more. A jar refers back to its head, so
    * the pair would otherwise outlive the snapshot as garbage, left to the
    * cycle collector. A later read parses the cookies anew, charged to
    * nothing. A token this head was not handed is left untouched, and so is
    * a jar charged to another one.
    *
    * @param Bodies $Bodies The snapshot's own ledger token.
    */
   public function revoke (Bodies $Bodies): void
   {
      // ? This head hands it to the next jar
      if ($this->Bodies === $Bodies) {
         $this->Bodies = null;
      }

      // ? The jar built from this head is charged to it
      if (isSet($this->Cookies) && $this->Cookies->Bodies === $Bodies) {
         $this->Cookies->Bodies = null;
         unset($this->Cookies);
      }
   }

   /**
    * Drop the parsed cookies once the `Cookie` field changed: the next read
    * parses the field anew — still charged to the ledger a deferred snapshot
    * handed the parser (`Request::capture()`), never to none.
    */
   private function reset (): void
   {
      // ! The ledger the parsed cookies are charged to, if any
      $Bodies = isSet($this->Cookies) ? $this->Cookies->Bodies : null;

      // @
      unset($this->Cookies);
      // ? A ledger this head does not hand out itself (`$Bodies`) goes to the
      //   next jar now; this head's own reaches the next one when it is built
      if ($Bodies !== null && $Bodies !== $this->Bodies) {
         $this->Cookies = new Cookies($this);
         $this->Cookies->Bodies = $Bodies;
      }
   }

   /**
    * Build the field map from the raw header block (`raw`).
    *
    * A head with no raw block that is already built — an HTTP/2 head, whose
    * fields were adopted — keeps its field map: there is nothing to parse it
    * from.
    *
    * @return bool
    */
   public function build (): bool
   {
      // ? No raw block to parse (an HTTP/2 head): keep the field map built
      if ($this->raw === '' && $this->built) {
         return true;
      }

      $fields = [];

      foreach (explode("\r\n", $this->raw) as $field) {
         if ($field === '') {
            continue;
         }

         $sepPos = strpos($field, ':');
         if ($sepPos === false) {
            continue;
         }

         $key = substr($field, 0, $sepPos);
         if ($key === '' || strpos($key, ' ') !== false || strpos($key, "\t") !== false) {
            continue;
         }

         $value = trim(substr($field, $sepPos + 1), " \t");

         // @ Normalize field name to lowercase (RFC 9110 §5.1: case-insensitive).
         //   Stored once at parse time so get() / cookie parsing / duplicate
         //   detection are all O(1) lowercase lookups.
         $key = strtolower($key);

         if ( isSet($fields[$key]) ) {
            if ( is_string($fields[$key]) ) {
               $fields[$key] = [
                  $fields[$key]
               ];
            }

            $fields[$key][] = $value;
         }
         else {
            $fields[$key] = $value;
         }
      }

      // * Data
      $this->fields = $fields;
      // * Metadata
      $this->built = true;

      return true;
   }
}
