<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Resources;


use function spl_object_id;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

use Bootgly\ABI\Events\Emitter;
use Bootgly\ABI\Resources\Cache\Config;
use Bootgly\ABI\Resources\Cache\Driver;
use Bootgly\ABI\Resources\Cache\Drivers;
use Bootgly\ABI\Resources\Cache\Events;


/**
 * Cache facade.
 *
 * Single entry point for the cache layer: selects the active blocking driver,
 * applies the configured key prefix, and adds get-or-compute via resolve().
 * Async, event-loop-aware Redis lives separately under ADI/Databases/KV.
 */
class Cache
{
   /**
    * The longest TTL a write applies, in seconds: `2^31 - 1`, about 68 years.
    *
    * A larger TTL saturates here, the largest every driver keeps as a deadline: APCu
    * truncates a TTL to 32 signed bits (`2^31` expires at once, `2^32 + 5` lives 5 s), the
    * `now + TTL` of the File and Shared drivers overflows past `PHP_INT_MAX - now` to a
    * float, a `TypeError` there, and Redis refuses an `EX` whose milliseconds overflow its
    * clock.
    */
   public const int HORIZON = 2_147_483_647;

   // * Config
   public Config $Config;

   // * Data
   public Drivers $Drivers;
   public protected(set) Driver $Driver;

   // * Metadata
   protected string $prefix;


   /**
    * Create a cache facade backed by a built-in or injected driver.
    *
    * When `$Driver` is given, registry lookup is skipped — no built-in driver
    * is resolved or connected, even if `$Driver->Config->driver` names an
    * unregistered driver or the default `'file'` driver. Omit `$config` (or
    * pass `[]` or `$Driver->Config` itself) so the facade and driver share one
    * `Config` (`prefix`, `TTL`, `classes`, `Clock`); passing a separate
    * configuration alongside `$Driver` is refused to prevent prefix and
    * allow-list divergence.
    *
    * @param array<string,mixed>|Config $config Sensitive: it may carry the Redis password.
    * @param null|Driver $Driver Pre-built driver instance; skips registry resolution.
    *
    * @throws InvalidArgumentException When a separate `$config` is passed alongside `$Driver`.
    */
   public function __construct (#[SensitiveParameter] array|Config $config = [], null|Driver $Driver = null)
   {
      // ? Keep one Config between facade and driver: diverging prefix or
      //   classes breaks clear()/invalidate() scoping and allow-list checks.
      if ($Driver !== null && $config !== [] && $config !== $Driver->Config) {
         throw new InvalidArgumentException(
            'Cache: cannot pass a separate config when injecting a Driver; configure the Driver\'s Config directly (or omit $config / pass $Driver->Config).'
         );
      }

      // * Config
      $this->Config = match (true) {
         $Driver !== null => $Driver->Config,
         $config instanceof Config => $config,
         default => new Config($config),
      };

      // * Data
      $this->Drivers = new Drivers($this->Config);
      $this->Driver = $Driver ?? $this->Drivers->fetch($this->Config->driver);

      // * Metadata
      $this->prefix = $this->Config->prefix;
   }

   public function fetch (string $key): mixed
   {
      $value = $this->Driver->fetch("{$this->prefix}{$key}");

      // @ Events — guarded so a no-listener fetch stays zero-allocation.
      // ! Direct Listeners read instead of check(): the call frame plus a
      //   repeated spl_object_id of process-stable enum cases is measurable
      //   on per-request cache reads (same pattern as Encoder_::encode).
      static $hit = null, $miss = null;
      $hit ??= spl_object_id(Events::Hit);
      $miss ??= spl_object_id(Events::Miss);

      $Emitter = Emitter::$Instance;
      if ($value !== null) {
         isSet($Emitter->Listeners[$hit]) && $Emitter->emit(Events::Hit, $key, $value);
      }
      else {
         isSet($Emitter->Listeners[$miss]) && $Emitter->emit(Events::Miss, $key);
      }

      // :
      return $value;
   }

   /**
    * Store a value under a key, replacing any entry it held.
    *
    * @param int $TTL Seconds the entry lives; `0` applies `Config->TTL`, where `0` means it never
    *    expires. A TTL past `HORIZON` saturates there.
    *
    * @throws InvalidArgumentException When `$TTL` is negative.
    * @throws RuntimeException When the driver's backend fails.
    * @param array<int,string> $tags
    */
   public function store (string $key, #[SensitiveParameter] mixed $value, int $TTL = 0, array $tags = []): bool
   {
      $TTL = $this->derive($TTL);

      return $this->Driver->store("{$this->prefix}{$key}", $value, $TTL, $tags);
   }

   /**
    * Store a value under a key only if no live entry holds it.
    *
    * @param int $TTL Seconds the entry lives; `0` applies `Config->TTL`, where `0` means it never
    *    expires. A TTL past `HORIZON` saturates there.
    *
    * @throws InvalidArgumentException When `$TTL` is negative.
    * @throws RuntimeException When the driver's backend fails.
    * @param array<int,string> $tags
    */
   public function create (string $key, #[SensitiveParameter] mixed $value, int $TTL = 0, array $tags = []): bool
   {
      $TTL = $this->derive($TTL);

      return $this->Driver->create("{$this->prefix}{$key}", $value, $TTL, $tags);
   }

   /**
    * Replace a key's value only if it still holds `$expected` (compare-and-swap).
    *
    * @param int $TTL Seconds the entry lives; `0` applies `Config->TTL`, where `0` means it never
    *    expires. A TTL past `HORIZON` saturates there.
    *
    * @throws InvalidArgumentException When `$TTL` is negative.
    * @throws RuntimeException When the driver's backend fails.
    * @param array<int,string> $tags
    */
   public function swap (
      string $key,
      #[SensitiveParameter] mixed $expected,
      #[SensitiveParameter] mixed $value,
      int $TTL = 0,
      array $tags = [],
   ): bool
   {
      $TTL = $this->derive($TTL);

      return $this->Driver->swap(
         "{$this->prefix}{$key}",
         $expected,
         $value,
         $TTL,
         $tags,
      );
   }

   public function evict (string $key, #[SensitiveParameter] mixed $expected): bool
   {
      return $this->Driver->evict("{$this->prefix}{$key}", $expected);
   }

   /**
    * Give a live entry a new lifetime from now, keeping its value.
    *
    * @param int $TTL Seconds the entry lives from now; `0` applies `Config->TTL`. Renewing slides a
    *    deadline, so the TTL it ends with must be above `0`: an entry meant to never expire is
    *    written with `store()`. A TTL past `HORIZON` saturates there.
    *
    * @throws InvalidArgumentException When `$TTL` is negative, or `0` while `Config->TTL` is `0`.
    * @throws RuntimeException When the driver's backend fails.
    */
   public function renew (string $key, int $TTL = 0): bool
   {
      $TTL = $this->derive($TTL);
      if ($TTL === 0) {
         throw new InvalidArgumentException(
            'Cache: renew() needs a TTL above 0 (Config->TTL is 0); store() writes an entry that never expires.'
         );
      }

      return $this->Driver->renew("{$this->prefix}{$key}", $TTL);
   }

   public function delete (string $key): bool
   {
      $deleted = $this->Driver->delete("{$this->prefix}{$key}");

      // @ Events — guarded so a no-listener delete stays zero-allocation
      $Emitter = Emitter::$Instance;
      $Emitter->check(Events::Evict) && $Emitter->emit(Events::Evict, $key, $deleted);

      // :
      return $deleted;
   }

   public function clear (): bool
   {
      return $this->Driver->clear();
   }

   public function check (string $key): bool
   {
      return $this->Driver->check("{$this->prefix}{$key}");
   }

   /**
    * Add to a counter, creating it at `$by` when absent.
    *
    * @param int $TTL Seconds the entry lives; `0` applies `Config->TTL`, where `0` means it never
    *    expires. A TTL past `HORIZON` saturates there.
    *
    * @throws InvalidArgumentException When `$TTL` is negative.
    * @throws RuntimeException When the driver's backend fails.
    */
   public function increment (string $key, int $by = 1, int $TTL = 0): int
   {
      $TTL = $this->derive($TTL);

      return $this->Driver->increment("{$this->prefix}{$key}", $by, $TTL);
   }

   /**
    * Subtract from a counter, creating it at `-$by` when absent.
    *
    * @param int $TTL Seconds the entry lives; `0` applies `Config->TTL`, where `0` means it never
    *    expires. A TTL past `HORIZON` saturates there.
    *
    * @throws InvalidArgumentException When `$TTL` is negative.
    * @throws RuntimeException When the driver's backend fails.
    */
   public function decrement (string $key, int $by = 1, int $TTL = 0): int
   {
      $TTL = $this->derive($TTL);

      return $this->Driver->decrement("{$this->prefix}{$key}", $by, $TTL);
   }

   public function remain (string $key): int
   {
      return $this->Driver->remain("{$this->prefix}{$key}");
   }

   public function invalidate (string $tag): bool
   {
      return $this->Driver->invalidate($tag);
   }

   public function purge (): int
   {
      return $this->Driver->purge();
   }

   /**
    * Fetch a key, computing and storing it on miss.
    *
    * A single fetch() decides hit/miss, so each resolve costs one driver read
    * (one round-trip on Redis). A stored `null` is indistinguishable from a
    * miss and is recomputed — do not cache `null` values.
    *
    * The store after the compute is unconditional: a `delete()` or
    * `invalidate()` that lands while the compute runs is overwritten with the
    * value read before it. Values a concurrent invalidation must win bind
    * themselves to a generation key read before the compute instead.
    *
    * @param int $TTL Seconds the computed entry lives; `0` applies `Config->TTL` (see `store()`).
    * @param array<int,string> $tags
    *
    * @throws InvalidArgumentException When `$TTL` is negative (before the compute runs).
    * @throws RuntimeException When the driver's backend fails.
    */
   public function resolve (string $key, int $TTL, Closure $compute, array $tags = []): mixed
   {
      // ?
      $TTL = $this->derive($TTL);

      // ?: Cache hit (null means miss — see docblock)
      $value = $this->fetch($key);
      if ($value !== null) {
         return $value;
      }

      // @ Compute and store on miss
      $value = $compute();
      $this->store($key, $value, $TTL, $tags);

      // :
      return $value;
   }

   /**
    * The TTL a write applies: `0` takes `Config->TTL`; one past `HORIZON` saturates there; a
    * negative one is refused, never read as "no expiry" (a TTL computed from a deadline already
    * past).
    */
   private function derive (int $TTL): int
   {
      // ?
      if ($TTL < 0) {
         throw new InvalidArgumentException("Cache: a TTL must not be negative ({$TTL} given).");
      }

      if ($TTL === 0) {
         $TTL = $this->Config->TTL;
      }

      // :
      return $TTL > self::HORIZON ? self::HORIZON : $TTL;
   }
}
