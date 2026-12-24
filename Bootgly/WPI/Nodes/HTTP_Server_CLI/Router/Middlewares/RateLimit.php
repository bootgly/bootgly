<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares;


use const DEBUG_BACKTRACE_IGNORE_ARGS;
use function chr;
use function constant;
use function count;
use function debug_backtrace;
use function defined;
use function extension_loaded;
use function floor;
use function function_exists;
use function hash;
use function inet_ntop;
use function inet_pton;
use function intdiv;
use function is_int;
use function is_numeric;
use function is_string;
use function max;
use function posix_geteuid;
use function str_pad;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use WeakMap;

use Bootgly\ABI\Clock;
use Bootgly\ABI\Context;
use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\API\Workables\Server\Middleware;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middleware\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit\Algorithms;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Sealing;


/**
 * Rate limiter middleware.
 *
 * Counters live in a shared Cache backend (shared-memory by default, or Redis),
 * so the limit is enforced across every worker process — fixing the historical
 * per-worker static-array behavior that multiplied the limit by worker count.
 *
 * Register and construct `RateLimit` at server boot (never lazily inside
 * per-request worker route closures) so missing extensions, SysV owner or
 * permission mismatches, and exhausted shared-memory segments fail fast before
 * serving live traffic. When injecting a custom `shared` `Cache`, call
 * `probe()` during startup. The default `shared` driver is per-host
 * (cross-worker on one machine); multi-host deployments must pass a
 * Redis-backed `Cache`.
 *
 * Hardening (audit F-4):
 *  - IPv6 keys are aggregated to a configurable prefix (default `/64`) so an
 *    attacker with a routed `/64` cannot mint 2⁶⁴ distinct keys.
 *  - A weighted sliding window (default) smooths the fixed-window boundary burst.
 *  - An optional cross-worker global ceiling caps aggregate request volume.
 *  - The counter key is pluggable (IP by default, or any identity/API key) via a
 *    `key` resolver closure.
 *  - Every logical policy has a stable namespace. Distinct constructor source
 *    lines are isolated by default; `scope` deliberately shares principal counters,
 *    while `globalScope` can share only the application-wide ceiling.
 *    Factories, subclasses, or multiple expressions on one source line that
 *    create independent policies must pass explicit scopes. A shared global
 *    scope is intended for route-disjoint policies, so one request is counted once.
 */
class RateLimit implements Middleware, Sealing
{
   // * Config
   public private(set) int $limit;
   public private(set) int $window;
   public private(set) bool $trustForwarded;
   public private(set) int $ipv6Prefix;
   public private(set) int $globalLimit;
   public private(set) Algorithms $algorithm;
   public private(set) null|Closure $key;
   /**
    * The clock windows are counted on — the `clock` argument (a `Clock`, such
    * as the test double `Bootgly\ACI\Tests\Doubles\Fake\Clock`), or the
    * system Clock. Its `$time` (whole Unix seconds) is read once per request,
    * and it is handed to the default counter Cache.
    */
   public private(set) Clock $Clock;
   /**
    * The legacy closure given as the `clock` argument, or null.
    *
    * @deprecated 1.1.0 Read `$Clock`; a closure argument is wrapped into it.
    *    Removed in 2.0.0.
    */
   public private(set) null|Closure $clock;
   /** Stable identity for this policy's per-principal counters. */
   public private(set) string $scope;
   /** Stable identity for its optional aggregate counter. */
   public private(set) string $globalScope;
   /**
    * Optional custom refusal callback invoked when a request exceeds the limit.
    *
    * Receives `($Request, $Response)` after `X-RateLimit-*` and `Retry-After`
    * have been set and the response status has been primed to `429`. Returning
    * a response keeps `429`; throwing (e.g. a `Web\API\Problem`) propagates
    * cleanly with the rate-limit headers intact.
    *
    * @var null|Closure(Request,Response):object
    */
   public private(set) null|Closure $Fallback;

   // * Data
   protected Cache $Cache;
   /** Versioned, domain-separated prefix for per-principal counters. */
   private string $principalNamespace;
   /** Versioned, domain-separated prefix for the aggregate counter. */
   private string $globalNamespace;

   // * Metadata
   /** Shared cache key for the optional global aggregate counter. */
   private const string GLOBAL_KEY = '__global__';
   /** First 12 bytes of an IPv4-mapped IPv6 address, `::ffff:0:0/96`. */
   private const string MAPPED = "\0\0\0\0\0\0\0\0\0\0\xff\xff";
   /**
    * Default `shared` instances constructed under uid 0 whose SysV attach was
    * deferred until after privilege drop (or root-staying startup) so a root
    * master never pins a root-owned segment into demoted workers.
    *
    * @var null|WeakMap<self,true>
    */
   private static null|WeakMap $Deferred = null;
   /**
    * Number of default `shared` instances currently awaiting deferred
    * `verify()` after construction under uid 0.
    */
   public private(set) static int $deferred = 0;


   /**
    * Create a rate-limit policy.
    *
    * @param null|Clock|Closure $clock The clock windows are counted on (the
    *    system Clock when null). A closure returning a Unix timestamp is
    *    deprecated since 1.1.0 (removed in 2.0.0): pass a Clock.
    * @param int $window The counting window in seconds, from 1 to half of
    *    `Cache::HORIZON` (about 34 years). It is also the counters' TTL: a
    *    window below 1 would keep them forever, and the sliding algorithm
    *    keeps its counters two windows, which must fit `Cache::HORIZON`.
    *
    * @param null|Closure(Request,Response):object $Fallback Optional custom
    *    refusal callback invoked on `429` after `X-RateLimit-*` and
    *    `Retry-After` have been stamped. When null, the refusal answers
    *    `application/problem+json` if `Accept` prefers JSON (with
    *    `Vary: Accept`) and `'Too Many Requests'` otherwise.
    *
    * @throws InvalidArgumentException When `$window` is below 1 or above half of `Cache::HORIZON`.
    * @throws RuntimeException When the default `shared` store cannot attach or lacks ext-shmop/ext-sysvsem.
    */
   public function __construct (
      int $limit = 60,
      int $window = 60,
      bool $trustForwarded = false,
      int $ipv6Prefix = 64,
      int $globalLimit = 0,
      Algorithms $algorithm = Algorithms::Sliding,
      null|Closure $key = null,
      null|Clock|Closure $clock = null,
      null|Cache $Cache = null,
      null|string $scope = null,
      null|string $globalScope = null,
      null|Closure $Fallback = null
   )
   {
      // ?
      if ($window < 1) {
         throw new InvalidArgumentException("RateLimit: window must be at least 1 second ({$window} given).");
      }
      $ceiling = intdiv(Cache::HORIZON, 2);
      if ($window > $ceiling) {
         throw new InvalidArgumentException("RateLimit: window must be at most {$ceiling} seconds ({$window} given).");
      }

      // * Config
      $this->limit = $limit;
      $this->window = $window;
      // ? Key selection (audit F-3). Default keys on the immutable TCP transport
      //   peer (`$Request->peer`), which a client cannot spoof — so an attacker
      //   co-located with / behind a trusted proxy cannot evade the limit by
      //   rotating X-Forwarded-For. Set true ONLY behind a genuinely trusted
      //   proxy chain, to key on the proxy-derived `$Request->address` instead.
      $this->trustForwarded = $trustForwarded;
      // ? IPv6 aggregation prefix (audit F-4): mask IPv6 keys to this network
      //   length so a routed /64 maps to ONE bucket. IPv4 keys are unaffected.
      $this->ipv6Prefix = $ipv6Prefix;
      // ? Optional cross-worker global ceiling (audit F-4): 0 disables it.
      $this->globalLimit = $globalLimit;
      // ? Counting algorithm (audit F-4): sliding window by default.
      $this->algorithm = $algorithm;
      // ? Pluggable key resolver (audit F-4): `fn (Request): null|string`.
      //   Return a custom key (identity, API key, …) or null to fall back to
      //   the IP key. Lets callers rate-limit on something other than the IP.
      $this->key = $key;
      // ? Clock (1.1.0): a Clock — or, deprecated and removed in 2.0.0, a
      //   closure returning a Unix timestamp, read through `Clock::adapt()` as
      //   `(int) $clock()`, the reading it always had.
      $this->clock = $clock instanceof Closure ? $clock : null;
      $this->Clock = match (true) {
         $clock instanceof Clock => $clock,
         $clock instanceof Closure => Clock::adapt($clock),
         default => new Clock
      };
      // ? A route set is materialized independently inside every worker. A
      //   random/object identity would therefore split one logical quota into
      //   per-worker buckets. The construction site is deterministic across
      //   those worker-local builds; factories or rolling deployments that
      //   need an identity independent of source location pass `scope`.
      $this->scope = $scope === null
         ? self::locate()
         : self::validate($scope, 'scope');
      $this->globalScope = $globalScope === null
         ? $this->scope
         : self::validate($globalScope, 'globalScope');
      $this->Fallback = $Fallback;

      // @ Version and domain separation prevent a custom principal named
      //   `__global__` from reaching the aggregate counter. Window/algorithm
      //   semantics prevent explicitly shared but incompatible policies from
      //   inheriting one another's TTL or counter representation.
      $algorithmKey = $this->algorithm === Algorithms::Sliding
         ? 'sliding'
         : 'fixed';
      $this->principalNamespace = 'v2:p:'
         . hash('sha256', Context::qualify($this->scope))
         . ":{$algorithmKey}:{$this->window}:";
      $this->globalNamespace = 'v2:g:'
         . hash('sha256', Context::qualify($this->globalScope))
         . ":{$this->window}:";

      // * Data
      $this->Cache = $Cache ?? new Cache([
         'driver' => 'shared',
         'prefix' => Context::qualify('ratelimit:'),
         'clock' => $this->Clock,
      ]);

      // @ Verify the default shared-memory store eagerly so missing extensions
      //   or SysV owner/permission mismatches surface at startup instead of as
      //   HTTP 500 on the first live request. Under uid 0, check extensions
      //   only so a root master registering global middlewares before
      //   fork()+demote() never pins a root-owned segment into demoted workers;
      //   workers (and non-root servers) attach immediately, and callers may
      //   also invoke probe() explicitly.
      if ($Cache === null) {
         if (function_exists('posix_geteuid') === false || posix_geteuid() !== 0) {
            $this->probe();
         }
         else {
            if (extension_loaded('shmop') === false || extension_loaded('sysvsem') === false) {
               throw new RuntimeException('The Shared-memory cache driver requires ext-shmop and ext-sysvsem.');
            }
            if (self::$Deferred === null) {
               /** @var WeakMap<self,true> $Deferred */
               $Deferred = new WeakMap();
               self::$Deferred = $Deferred;
            }
            self::$Deferred[$this] = true;
            self::$deferred = count(self::$Deferred);
         }
      }
   }

   /**
    * Probe every default `shared` instance whose SysV attach was deferred
    * under uid 0.
    *
    * Invoked by the server once the runtime identity is established (inside a
    * demoted startup child or directly when staying root) so SysV ownership,
    * permission or attach failures abort startup before workers serve traffic.
    *
    * @throws RuntimeException When any deferred `shared` store cannot attach or fails its SysV guard.
    */
   public static function verify (): void
   {
      // ? Nothing deferred
      if (self::$Deferred === null) {
         self::$deferred = 0;

         return;
      }

      // @@ Snapshot pending instances so verified entries can be cleared safely
      $Pending = [];
      foreach (self::$Deferred as $Instance => $_) {
         $Pending[] = $Instance;
      }
      try {
         foreach ($Pending as $Instance) {
            $Instance->probe();
            unset(self::$Deferred[$Instance]);
         }
      }
      finally {
         self::$deferred = count(self::$Deferred);
      }
   }

   /**
    * Eagerly attach and verify the counter store before serving live requests.
    *
    * When backed by the `shared` SysV driver, calls `Shared::probe()` so
    * missing extensions, SysV owner/permission/attach errors and exhausted
    * segment capacity surface at startup rather than on the first request.
    * No-op for other drivers.
    *
    * @throws RuntimeException When the `shared` driver cannot attach, fails its SysV guard, or has no writable capacity.
    */
   public function probe (): void
   {
      if ($this->Cache->Driver instanceof Shared) {
         $this->Cache->Driver->probe();
      }
   }

   public function process (object $Request, object $Response, Closure $next): object
   {
      // !
      $now = $this->Clock->time;

      // @ Resolve the counter key (audit F-4): pluggable resolver first, then
      //   the default IP key with IPv6 aggregation.
      $key = null;
      if ($this->key !== null) {
         $resolved = ($this->key)($Request);
         if (is_string($resolved) && $resolved !== '') {
            $key = $resolved;
         }
      }
      if ($key === null) {
         // @ Spoof-proof key by default: the immutable transport peer. Opt into
         //   the proxy-derived application IP only when the chain is trusted.
         $IP = $this->trustForwarded
            ? $Request->address // @phpstan-ignore-line
            : $Request->peer;   // @phpstan-ignore-line
         $key = self::mask((string) $IP, $this->ipv6Prefix);
      }
      $key = $this->principalNamespace . $key;

      // @ Count this request under the configured algorithm.
      if ($this->algorithm === Algorithms::Sliding) {
         [$count, $reset] = $this->slide($key, $now);
      }
      else {
         $count = $this->Cache->increment($key, 1, $this->window);
         $TTL = $this->Cache->remain($key);
         $reset = $TTL > 0
            ? $now + $TTL
            : $now + $this->window;
      }

      $remaining = $this->limit - $count;

      // @ Set rate limit headers
      $limitHeader = (string) $this->limit;
      $remainingHeader = (string) max(0, (int) floor($remaining));
      $resetHeader = (string) $reset;
      $Response->Header->set('X-RateLimit-Limit', $limitHeader); // @phpstan-ignore-line
      $Response->Header->set('X-RateLimit-Remaining', $remainingHeader); // @phpstan-ignore-line
      $Response->Header->set('X-RateLimit-Reset', $resetHeader); // @phpstan-ignore-line

      // ? Per-key limit exceeded
      if ($remaining < 0) {
         $retryHeader = (string) max(1, $reset - $now);
         $Response->Header->set('Retry-After', $retryHeader); // @phpstan-ignore-line

         return Refusal::respond(
            $Request,
            $Response,
            code: 429,
            body: 'Too Many Requests',
            Fallback: $this->Fallback,
            headers: [
               'X-RateLimit-Limit' => $limitHeader,
               'X-RateLimit-Remaining' => $remainingHeader,
               'X-RateLimit-Reset' => $resetHeader,
               'Retry-After' => $retryHeader,
            ]
         );
      }

      // ? Optional global ceiling (audit F-4): an aggregate cross-worker cap a
      //   distributed/botnet client cannot dodge by spreading across keys. Only
      //   counted for requests that passed the per-key check.
      if ($this->globalLimit > 0) {
         $globalKey = $this->globalNamespace . self::GLOBAL_KEY;
         $globalCount = $this->Cache->increment($globalKey, 1, $this->window);
         if ($globalCount > $this->globalLimit) {
            $globalTTL = $this->Cache->remain($globalKey);
            $retry = $globalTTL > 0 ? $globalTTL : $this->window;
            $retryHeader = (string) max(1, $retry);
            $Response->Header->set('Retry-After', $retryHeader); // @phpstan-ignore-line

            return Refusal::respond(
               $Request,
               $Response,
               code: 429,
               body: 'Too Many Requests',
               Fallback: $this->Fallback,
               headers: [
                  'X-RateLimit-Limit' => $limitHeader,
                  'X-RateLimit-Remaining' => $remainingHeader,
                  'X-RateLimit-Reset' => $resetHeader,
                  'Retry-After' => $retryHeader,
               ]
            );
         }
      }

      // :
      return $next($Request, $Response);
   }

   /**
    * Seal a deferred `429` refusal produced by a custom `$Fallback` so
    * `X-RateLimit-*` and `Retry-After` stay attached and an accidental 2xx/3xx
    * status is normalized back to `429`.
    */
   public function seal (Request $Request, Response $Response): void
   {
      Refusal::seal($Request, $Response, 429);
   }

   /**
    * Weighted sliding-window count for `$key` at time `$now` (audit F-4).
    *
    * Blends the current fixed window with the fraction of the previous window
    * still inside the sliding view, so a burst straddling a boundary no longer
    * grants a fresh `limit`. Two counters per key, both kept for two windows.
    *
    * @return array{float|int, int} `[estimated count, reset timestamp]`.
    */
   protected function slide (string $key, int $now): array
   {
      $window = $this->window;
      $index = intdiv($now, $window);          // current window index
      $elapsed = $now - ($index * $window);     // seconds into the current window
      $weight = ($window - $elapsed) / $window; // previous-window fraction still in view

      $currentKey = "{$key}:{$index}";
      $previousKey = "{$key}:" . ($index - 1);

      // @ Increment the current bucket; keep both buckets alive across two
      //   windows so the previous count is still readable here.
      $current = $this->Cache->increment($currentKey, 1, $window * 2);
      $previousRaw = $this->Cache->fetch($previousKey);
      $previous = is_numeric($previousRaw) ? (int) $previousRaw : 0;

      $estimated = $current + ($previous * $weight);
      // Once the next boundary passes, the previous-window contribution decays.
      $reset = ($index + 1) * $window;

      return [$estimated, $reset];
   }

   /**
    * Derive the same default policy identity when a lazy route declaration is
    * materialized independently by multiple workers.
    *
    * Two intentional policies produced by one factory or physical source line
    * must pass an explicit `scope`; source movement resets the automatic namespace once.
    */
   private static function locate (): string
   {
      $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8);
      $frame = null;
      foreach ($trace as $index => $candidate) {
         if (
            $index > 0
            && is_string($candidate['file'] ?? null)
            && is_int($candidate['line'] ?? null)
         ) {
            $frame = $candidate;

            break;
         }
      }
      if ($frame === null) {
         throw new InvalidArgumentException(
            'RateLimit requires an explicit scope when its construction site cannot be identified.'
         );
      }

      $file = $frame['file'];
      $line = $frame['line'];
      foreach (['BOOTGLY_WORKING_DIR', 'BOOTGLY_ROOT_DIR'] as $rootName) {
         if (defined($rootName)) {
            $root = (string) constant($rootName);
            if (str_starts_with($file, $root)) {
               $file = $rootName . ':' . substr($file, strlen($root));

               break;
            }
         }
      }

      return 'auto:' . hash('sha256', "{$file}:{$line}");
   }

   /** Validate an explicit policy namespace before hashing it into cache keys. */
   private static function validate (string $scope, string $parameter): string
   {
      $length = strlen($scope);
      if ($length === 0 || $length > 256 || trim($scope) === '') {
         throw new InvalidArgumentException(
            "RateLimit {$parameter} must contain between 1 and 256 non-whitespace bytes."
         );
      }

      return $scope;
   }

   /**
    * Aggregate an IPv6 address to its `/$prefix` network (audit F-4); pass any
    * non-IPv6 value (IPv4, a non-IP custom key) through unchanged. An
    * IPv4-mapped address (`::ffff:192.0.2.1`), what a dual-stack listener sees
    * for an IPv4 client, answers as the IPv4 address it is.
    */
   protected static function mask (string $ip, int $prefix): string
   {
      $packed = @inet_pton($ip);
      // Not an IPv6 address (IPv4 packs to 4 bytes; invalid → false).
      if ($packed === false || strlen($packed) !== 16) {
         return $ip;
      }
      // ? IPv4-mapped (RFC 4291 §2.5.5.2): aggregated as IPv6, every IPv4
      //   client of a dual-stack listener would share the one `::/64` counter
      if (str_starts_with($packed, self::MAPPED)) {
         $mapped = inet_ntop(substr($packed, 12));

         return $mapped === false ? $ip : $mapped;
      }

      if ($prefix < 0) {
         $prefix = 0;
      }
      else if ($prefix > 128) {
         $prefix = 128;
      }

      // @ Zero every bit beyond the network portion.
      $fullBytes = intdiv($prefix, 8);
      $remainder = $prefix % 8;

      $network = substr($packed, 0, $fullBytes);
      if ($remainder !== 0 && $fullBytes < 16) {
         $maskByte = chr((0xFF << (8 - $remainder)) & 0xFF);
         $network .= ($packed[$fullBytes] & $maskByte);
      }
      $network = str_pad($network, 16, "\x00");

      $normalized = inet_ntop($network);

      return ($normalized === false ? $ip : $normalized) . "/{$prefix}";
   }
}
