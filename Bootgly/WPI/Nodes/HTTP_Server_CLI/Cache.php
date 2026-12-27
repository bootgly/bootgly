<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI;


use function array_key_exists;
use function array_key_first;
use function count;
use function is_array;
use function is_float;
use function is_int;
use function is_string;
use function preg_match;
use function sprintf;
use function strlen;
use function strpos;
use function substr;
use function substr_replace;
use function time;

use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Raw\Header;


/**
 * Per-worker route response cache (L1).
 *
 * Stores fully built HTTP/1.1 wire bytes keyed by request method, exact
 * authority, target (path + query), forwarded selectors, and the supported
 * request variance for routes that opt in via
 * `Router->route(..., cache: <ttl>)`.
 * A hit is served from `Encoder_::encode()` before routing, middleware,
 * handler and serialization run — cached dynamic routes respond at
 * static-route speed.
 *
 * The store is a dumb TTL'd key→wire map: every request-side guard
 * (method, credentials, connection state) and response-side guard (status,
 * streaming/encoding state, cookies) lives at the call sites, which own the
 * Request/Response context.
 *
 * Scope is deliberately per-worker (static array): in-process reads are
 * nanosecond-scale, while any cross-worker store (SysV shm, Redis) costs
 * microseconds per request at the front of the hot path. Each worker warms
 * its own slots within one TTL window.
 *
 * Stored wires are charged at their allocator footprint (`Buffers::weigh()`
 * of each) to the worker memory budget, in its Resident share — at most a
 * quarter of `TCP_Server_CLI::$maxWorkerPendingBytes`. A store that does not
 * fit evicts the oldest entries first; when nothing evictable is left, the
 * response is simply not cached. A wire that is also queued as output is
 * charged twice, which errs on the safe side.
 */
class Cache
{
   // * Config
   /**
    * Max cached entries per worker (FIFO eviction).
    */
   public const int ENTRIES_LIMIT = 512;
   /**
    * Max cache key length — framed method, authority, target, raw forwarded
    * fields and the optional Accept-Language request selector.
    */
   public const int KEY_LIMIT = 2048;
   /**
    * Max stored wire size (status line + headers + body) per entry.
    */
   public const int WIRE_LIMIT = 1048576;
   /**
    * Max aggregate stored wire bytes per worker.
    *
    * A raw ceiling under the worker memory budget, which holds the stored
    * wires at their allocator footprint within a quarter of
    * `TCP_Server_CLI::$maxWorkerPendingBytes`. Configure before the worker
    * starts; flush before lowering it on a live worker. A non-positive value
    * disables storage.
    */
   public static int $maxBytes = 64 * 1024 * 1024;
   /**
    * Byte length of the RFC 9110 IMF-fixdate produced by Header::stamp().
    */
   private const int DATE_LENGTH = 29;

   // * Data
   /**
    * Cached entries: key => [wire bytes, expiration, Date value offset, stamped second].
    *
    * Public: the encoder's hot path reads `Cache::$entries !== []` directly
    * (a method frame there would tax every request of every server). Treat as
    * read-only — mutate only through store()/flush(). (Kept publicly writable
    * until 2.0 for 1.x SemVer compatibility.)
    *
    * @var array<array-key,array{0:string,1:int,2:int,3:int}>
    */
   public static array $entries = [];
   /**
    * Exact sum of the stored wire lengths in entries.
    *
    * Public for diagnostics and tests; treat as read-only. Mutating operations
    * reconcile it from entries before applying an admission decision because
    * entries itself must remain public for the encoder's zero-frame hit gate.
    */
   public static int $bytes = 0;
   /**
    * Admission pre-gate: URIs that have EVER stored an entry on this worker.
    *
    * The encoders test membership on the raw request URI before paying the
    * key composition + lookup, so never-cached routes (the common case) skip
    * the whole replay path. Deliberately a superset of the live entries —
    * evictions and expirations do not remove URIs (a stale member only costs
    * that URI the old compose-then-miss path); bounded by a periodic clear.
    *
    * @var array<string,true>
    */
   public static array $URIs = [];
   /**
    * Monotonic invalidation generation for delayed route-cache writers.
    *
    * Response captures this value when it is bound to a request. A deferred
    * clone from before flush() must not repopulate entries after the lifecycle
    * transition that invalidated it. Public for the same hot-path reason as
    * entries/URIs; treat as read-only outside this class.
    */
   public static int $generation = 0;
   /**
    * Extra forwarding fields (lowercase names) a `TrustedProxy` was
    * configured to read — its `header` and `relay` (`cf-connecting-ip`).
    *
    * Filled by the middleware's constructor. Like the built-in
    * X-Forwarded-For / X-Forwarded-Proto / X-Real-IP selectors, each one is
    * framed into the key (`compose()`) and blocks storage (`Response::stash()`):
    * the middleware can rewrite `$Request->address` from it after the early
    * cache lookup, so one visitor's representation must never be replayed to
    * another. Only grows — a superset only splits keys or skips storage.
    * Public for the same hot-path reason as entries; treat as written only by
    * `TrustedProxy`.
    *
    * @var array<array-key,true>
    */
   public static array $forwarded = [];

   // * Metadata
   /**
    * Monotonic counter behind every unshareable identity/claim marker: a state
    * that cannot be proven equal to another gets a value that never repeats, so
    * the request is served cold instead of risking a cross-principal hit.
    */
   private static int $unshared = 0;
   /**
    * Footprint of the stored wires in the worker memory budget (Resident
    * share), created on first use.
    */
   private static null|Buffers $Buffers = null;


   /**
    * Compose the stable route-cache key for one request.
    *
    * Every component is length-framed rather than delimiter-separated: HTTP
    * request targets and field values can contain delimiter-like bytes, so
    * concatenation would permit distinct requests to collide. Transport scheme
    * (`$Request->scheme`), accepting listener index (`$Request->listener`),
    * and exact authority are part of the primary key because a multi-listener
    * worker may serve multiple ports/schemes simultaneously and application
    * routing, access policy, or generated links can depend on all three. Raw
    * TrustedProxy inputs are also framed: that
    * middleware can change application address/scheme after cache lookup, so
    * a forwarded request must never read an entry primed without those fields.
    * That covers the built-in forwarding fields and every configured one
    * (`$forwarded`).
    *
    * When language variance is enabled, preserve the exact parsed request
    * field (including absent, empty and repeated-field distinctions). Using
    * only the negotiated locale would be unsafe for handlers that also read
    * the raw Accept-Language field while declaring `Vary: Accept-Language`.
    */
   public static function compose (Request $Request, bool $varyLanguage = false): string
   {
      $headers = $Request->headers;
      /** @var null|string|array<int,string> $forwardedProto */
      $forwardedProto = array_key_exists('x-forwarded-proto', $headers)
         ? $headers['x-forwarded-proto']
         : null;
      /** @var null|string|array<int,string> $forwardedFor */
      $forwardedFor = array_key_exists('x-forwarded-for', $headers)
         ? $headers['x-forwarded-for']
         : null;
      /** @var null|string|array<int,string> $realIP */
      $realIP = array_key_exists('x-real-ip', $headers)
         ? $headers['x-real-ip']
         : null;

      $key = '7'
         . self::frame($Request->scheme)
         . self::frame((string) $Request->listener)
         . self::frame($Request->method)
         . self::frame($Request->host)
         . self::frame($Request->URI)
         . self::frame($forwardedProto)
         . self::frame($forwardedFor)
         . self::frame($realIP);

      // ! Configured TrustedProxy `header`/`relay` fields — the `F` marker
      //   cannot open a frame (`N`/`S`/`A`), so the key stays unambiguous.
      //   None configured: the key is byte-identical to the built-in shape.
      foreach (self::$forwarded as $name => $_) {
         /** @var null|string|array<int,string> $field */
         $field = array_key_exists($name, $headers)
            ? $headers[$name]
            : null;

         // ! A numeric token name (`123`) arrives as an int key
         $key .= 'F' . self::frame((string) $name) . self::frame($field);
      }

      $key .= self::frame(self::identify($Request));

      if ($varyLanguage === false) {
         return "{$key}V0";
      }

      /** @var null|string|array<int,string> $language */
      $language = array_key_exists('accept-language', $headers)
         ? $headers['accept-language']
         : null;

      return "{$key}V1" . self::frame($language);
   }

   /**
    * Identify the admitted principal this entry belongs to (audit 2026-07-27 H1).
    *
    * Cache replay runs AFTER global admission, so a global middleware pipeline
    * can admit two DIFFERENT valid principals that reach the same
    * method/authority/URI. Without the principal in the key, the second one
    * replays the first one's raw wire and never runs the handler. Only
    * `Cookie` and `Authorization` had dedicated replay guards; a custom
    * credential such as `X-API-Key` reached this state.
    *
    * An anonymous request returns `null` — the overwhelmingly common case,
    * costing three property reads and no allocation, so public routes keep
    * sharing one entry exactly as before.
    *
    * A non-scalar identity cannot be proven equal to another instance, so it
    * yields a value that never repeats: the request is served cold rather than
    * risking a cross-principal hit.
    */
   private static function identify (Request $Request): null|string
   {
      $identity = $Request->identity;
      $claims = $Request->claims;
      $attributes = $Request->attributes;

      // ?: Anonymous — nothing admitted, nothing to partition on.
      if ($identity === null && $claims === [] && $attributes === []) {
         return null;
      }

      // ! Three FIXED slots, each length-framed like every other key component,
      //   and the identity slot carries its PHP type.
      //
      //   Concatenating raw markers with a separator was ambiguous in two ways
      //   that both let distinct principals share one entry: an identity whose
      //   own text contained the separator and a marker prefix reproduced the
      //   string a different principal built from its claims, and a scalar was
      //   stringified so integer `1` and string `"1"` were indistinguishable.
      //   A fixed slot count also stops an absent bag from shifting positions.
      // ! The identity goes through the SAME canonical encoder as the bags.
      //   Interpolating a scalar stringifies it: the adjacent finite doubles
      //   `1.0` and `1.0000000000000002` both rendered as `float:1`, so the
      //   second principal reused the first one's entry.
      $mark = self::frame(self::encode($identity));

      foreach ([$claims, $attributes] as $bag) {
         if ($bag === []) {
            $mark .= self::frame(null);
            continue;
         }

         $mark .= self::frame(self::encode($bag));
      }

      return $mark;
   }

   /**
    * Serialize one claim/attribute bag into a canonical, TYPE-TAGGED string.
    *
    * `json_encode()` erases distinctions the application itself can act on: a
    * float `1.0` and an integer `1` both render as `1`, so two principals whose
    * only difference was a claim's TYPE composed the same key and one replayed
    * the other's wire. Every scalar therefore carries its type tag, every string
    * its length, and every composite its arity — and anything that cannot be
    * compared structurally (object, resource, closure) makes the state
    * unshareable instead of collapsing onto a peer.
    */
   private static function encode (mixed $value): string
   {
      // ? Composite — recurse over the pairs in their own order, which is part
      //   of the state: two bags differing only in order are not the same bag.
      if (is_array($value)) {
         $encoded = 'A' . count($value) . ':';
         foreach ($value as $key => $item) {
            $encoded .= self::encode($key) . self::encode($item);
         }

         return "{$encoded};";
      }

      // :
      return match (true) {
         $value === null => 'N;',
         $value === true => 'B1;',
         $value === false => 'B0;',
         is_int($value) => "I{$value};",
         // ! 17 significant digits round-trip every double exactly, and the tag
         //   keeps `1.0` distinct from the integer `1`.
         is_float($value) => 'D' . sprintf('%.17G', $value) . ';',
         is_string($value) => 'S' . strlen($value) . ':' . $value . ';',
         // ? Unprovable equality — force a miss instead of guessing.
         default => 'U' . ++self::$unshared . ';'
      };
   }

   /**
    * Length-frame one scalar or repeated request-key component.
    *
    * @param null|string|array<int,string> $value
    */
   private static function frame (null|string|array $value): string
   {
      if ($value === null) {
         return 'N';
      }

      if (is_array($value)) {
         $frame = 'A' . count($value) . ':';
         foreach ($value as $entry) {
            $frame .= strlen($entry) . ":{$entry}";
         }

         return $frame;
      }

      return 'S' . strlen($value) . ":{$value}";
   }


   /**
    * Normalize a public string key exactly as PHP normalizes array keys.
    */
   private static function normalize (string $key): int|string
   {
      /** @var array<array-key,true> $keys */
      $keys = [$key => true];
      $index = array_key_first($keys);

      return $index ?? $key;
   }

   /**
    * Locate a canonical Date value inside the final HTTP/1.1 response head.
    */
   private static function locate (string $wire): int
   {
      $head = 0;

      // ! A cached wire may begin with one or more informational responses.
      //   Only the following final 200 head owns the refreshable Date field.
      while (true) {
         $separator = strpos($wire, "\r\n\r\n", $head);
         if ($separator === false) {
            return -1;
         }

         $statusEnd = strpos($wire, "\r\n", $head);
         if ($statusEnd === false || $statusEnd > $separator) {
            return -1;
         }

         $status = substr($wire, $head, $statusEnd - $head);
         if (
            preg_match(
               '/\AHTTP\/1\.1 ([0-9]{3})(?: [^\r\n]*)?\z/D',
               $status,
               $matches
            ) !== 1
         ) {
            return -1;
         }

         $code = (int) $matches[1];
         if ($code < 100 || $code >= 200) {
            break;
         }

         // ! 101 is terminal, never an interim block before a final response.
         if ($code === 101) {
            return -1;
         }

         $head = $separator + 4;
      }

      // ? stash() admits only final 200 responses. Direct structural callers
      //   fail closed when their wire does not share that contract.
      if ($code !== 200) {
         return -1;
      }

      $search = $statusEnd;
      while (true) {
         $field = strpos($wire, "\r\nDate: ", $search);
         if ($field === false || $field >= $separator) {
            return -1;
         }

         $offset = $field + 8;
         $dateEnd = $offset + self::DATE_LENGTH;
         if (
            $dateEnd <= $separator
            && substr($wire, $dateEnd, 2) === "\r\n"
            && preg_match(
               '/\A(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), [0-9]{2} '
                  . '(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) '
                  . '[0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT\z/D',
               substr($wire, $offset, self::DATE_LENGTH)
            ) === 1
         ) {
            return $offset;
         }

         // ? A malformed duplicate must not hide a later canonical field.
         $search = $offset;
      }
   }


   /**
    * Reconcile aggregate wire accounting with the public entries map.
    *
    * Trusted in-process code may have grown the map past what the worker
    * memory budget admits; the oldest entries then go first.
    */
   private static function synchronize (): void
   {
      // !
      $Buffers = self::$Buffers ??= new Buffers(Shares::Resident);
      $bytes = 0;
      $footprint = 0;
      foreach (self::$entries as $entry) {
         $size = strlen($entry[0]);
         $bytes += $size;
         $footprint += Buffers::weigh($size);
      }

      // @@ FIFO eviction until the footprint fits (an empty map always does)
      while ($Buffers->reserve($footprint) === false) {
         $key = array_key_first(self::$entries);
         if ($key === null) {
            break;
         }

         $size = strlen(self::$entries[$key][0]);
         $bytes -= $size;
         $footprint -= Buffers::weigh($size);
         unset(self::$entries[$key]);
      }

      self::$bytes = $bytes;
   }

   /**
    * Evict one known entry and release its aggregate wire accounting.
    */
   private static function evict (int|string $key): void
   {
      $entry = self::$entries[$key] ?? null;
      if ($entry === null) {
         return;
      }

      $size = strlen($entry[0]);
      self::$bytes -= $size;
      unset(self::$entries[$key]);

      // @ Shrinking always fits
      self::$Buffers?->reserve(self::$Buffers->retained - Buffers::weigh($size));
   }


   /**
    * Fetch stored wire bytes by key, refreshing the Date header per second.
    *
    * Returns null on miss or on an expired entry (which is dropped).
    */
   public static function fetch (string $key): null|string
   {
      // ?
      $entry = self::$entries[$key] ?? null;

      if ($entry === null) {
         return null;
      }

      $now = time();

      // ? Expired — drop and fall through to the normal pipeline
      if ($entry[1] <= $now) {
         // ! entries is public for the encoder's frame-free hit gate. Reconcile
         //   before releasing so a trusted diagnostic/test assignment cannot
         //   leave the aggregate ledger negative or permanently inflated.
         self::synchronize();
         self::evict($key);

         return null;
      }

      // @ Refresh the Date header once per second (fixed 29-byte IMF-fixdate);
      //   hits within the same second return the stored bytes with zero copies
      if ($entry[3] !== $now && $entry[2] >= 0) {
         $stamp = Header::stamp();

         // ! Keep the mutation length-neutral even if trusted in-process code
         //   changed the public entries map after admission.
         if (
            strlen($stamp) === self::DATE_LENGTH
            && self::locate($entry[0]) === $entry[2]
         ) {
            $entry[0] = substr_replace(
               $entry[0],
               $stamp,
               $entry[2],
               self::DATE_LENGTH
            );
         }
         else {
            $entry[2] = -1;
         }
         $entry[3] = $now;

         self::$entries[$key] = $entry;
      }

      // :
      return $entry[0];
   }

   /**
    * Store built wire bytes for one request key.
    *
    * Callers are responsible for request/response-side guards; this method
    * only enforces structural limits and the worker memory budget: when the
    * wire cannot fit even after evicting every other entry, nothing is
    * stored and the request keeps being served cold.
    */
   public static function store (string $key, string $wire, int $ttl, string $URI): void
   {
      $index = self::normalize($key);
      $wireSize = strlen($wire);

      // ! Reconcile before every mutation. Cache misses/stores are outside the
      //   hit hot path, and this preserves exact accounting while the
      //   encoder-visible static entries map remains publicly mutable until 2.0.
      self::synchronize();

      // ?
      if (
         $ttl <= 0
         || strlen($key) > self::KEY_LIMIT
         || $wireSize > self::WIRE_LIMIT
         || self::$maxBytes <= 0
         || $wireSize > self::$maxBytes
      ) {
         return;
      }

      /** @var Buffers $Buffers */
      $Buffers = self::$Buffers;
      $existing = self::$entries[$index] ?? null;
      $existingSize = $existing === null ? 0 : strlen($existing[0]);
      $retainedBytes = self::$bytes - $existingSize;
      $retainedEntries = count(self::$entries) + ($existing === null ? 1 : 0);
      $availableBytes = self::$maxBytes - $wireSize;
      $retainedFootprint = $Buffers->retained - Buffers::weigh($existingSize);
      $wireFootprint = Buffers::weigh($wireSize);

      // ? A wire the worker budget could not hold even with every other entry
      //   evicted is not cached — evicting first would empty the cache for nothing.
      if ($wireFootprint > $Buffers->available) {
         return;
      }

      // ? FIFO eviction until EVERY independent ceiling fits — the entry
      //   count, the raw bytes and the worker memory budget, whose
      //   reservation takes the final footprint once the first two fit. A
      //   replacement's old wire is excluded from the projection, while its
      //   array position remains stable when no peer needs eviction.
      while (
         $retainedEntries > self::ENTRIES_LIMIT
         || $retainedBytes > $availableBytes
         || $Buffers->reserve($retainedFootprint + $wireFootprint) === false
      ) {
         $evictionKey = null;
         foreach (self::$entries as $candidate => $entry) {
            if ($candidate === $index) {
               continue;
            }

            $evictionKey = $candidate;
            $size = strlen($entry[0]);
            $retainedBytes -= $size;
            $retainedFootprint -= Buffers::weigh($size);
            $retainedEntries--;
            break;
         }

         // ? Only the replacement itself remains. Its old size is already
         //   excluded and the validated new wire fits an empty cache's count
         //   and bytes, so the worker budget refused it: serve cold.
         if ($evictionKey === null) {
            return;
         }

         self::evict($evictionKey);
      }

      // ! Register the URI in the admission pre-gate set (bounded: cleared
      //   when it doubles the entry capacity; re-stores repopulate it).
      if (count(self::$URIs) > self::ENTRIES_LIMIT * 2) {
         self::$URIs = [];
      }
      self::$URIs[$URI] = true;

      // ! Locate only a canonical Date value in the final response head.
      $offset = self::locate($wire);

      self::$entries[$index] = [$wire, time() + $ttl, $offset, time()];
      self::$bytes = $retainedBytes + $wireSize;
   }

   /**
    * Flush every cached entry (worker-local).
    */
   public static function flush (): void
   {
      self::$generation++;
      self::$entries = [];
      self::$bytes = 0;
      self::$URIs = [];
      self::$Buffers?->release();
   }
}
