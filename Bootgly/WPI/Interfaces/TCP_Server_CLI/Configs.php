<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI;


use function inet_ntop;
use function inet_pton;
use function is_nan;
use function is_object;
use function is_string;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function trim;
use ArgumentCountError;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Argument;
use Bootgly\ABI\Code\__String\Bytes;
use Bootgly\ABI\Configs as Configuring;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs\Listener;


/**
 * Transport configuration of a TCP Server.
 *
 * Handed to `TCP_Server_CLI->configure()`, which accepts one Configs per
 * concern and applies them in any order.
 *
 * Named arguments only: `$Named` is a guard slot no named call ever fills, so
 * a positional `new Configs('0.0.0.0', 8080, 4)` is rejected by the engine
 * (and flagged by static analysis) before it can silently bind the wrong
 * values.
 *
 * The `passphrase` of the `secure` context never reaches a debug dump nor a
 * stack trace of its constructor.
 */
class Configs implements Configuring
{
   use Redactable;

   /** @var class-string<Listener> Exact Listener Configs class accepted in `$Listeners`. */
   protected const string LISTENER = Listener::class;


   // * Config
   /** Domain name or IP address to bind. */
   public private(set) string $host;
   /** Port number to bind. */
   public private(set) int $port;
   /** Number of worker processes to fork. */
   public private(set) int $workers;
   /** @var null|array<string,mixed> Secure SSL/TLS Stream Context options. */
   #[Secret(['passphrase'])]
   public private(set) null|array $secure;
   /** @var array<int,Listener> Additional listeners served alongside the primary endpoint. */
   public private(set) array $Listeners;
   /** User to drop privileges to after socket binding. */
   public private(set) null|string $user;
   /** Group to drop privileges to after socket binding. */
   public private(set) null|string $group;
   // # Recycling
   /**
    * Dispatches after which a worker recycles: its replacement is forked at
    * once while it stops accepting and drains its in-flight work like a
    * reload. What one dispatch is
    * belongs to the node: an accepted connection (TCP, WebSocket) or a request
    * (HTTP, keep-alive requests included). A worker whose slot's previous
    * worker still drains serves on past it — still accepting — until that
    * one is gone (one draining worker per slot). `0` never recycles.
    */
   public private(set) int $maxRequests;
   /**
    * Spread of each worker's own limit around `maxRequests`, as a fraction
    * (`0.1` = ±10%), so workers do not recycle together. From `0` to `1`.
    */
   public private(set) float $jitter;
   /**
    * Bytes of real memory (`memory_get_usage(true)`) past which a worker
    * recycles, checked between dispatches. It must lie between the memory a
    * worker starts with and `memory_limit`: a start refuses one that does
    * not, a reload turns it off. A worker whose slot's previous worker still
    * drains may stay past it until that one is gone: one drain at most
    * (`drainTimeout` + 5 s). `0` keeps the ceiling off.
    */
   public private(set) int $maxMemory;
   // # Observability
   /**
    * Register the transport and loop-lag probes in each worker: connections
    * accepted, closed, active and refused by reason, bytes received and
    * sent, and how late the worker's event loop runs — on
    * `Observability::$Instance`, built in the worker when none exists. Off,
    * nothing is built and nothing is paid on the hot paths.
    */
   public private(set) bool $collectors;


   /**
    * @param Argument $Named Guard slot — never pass it; it only rejects positional calls.
    * @param null|array<string,mixed> $secure Secure SSL/TLS Stream Context options.
    * @param int $maxRequests Dispatches after which a worker recycles (`0` = never).
    * @param float $jitter Spread of each worker's limit, a fraction from `0` to `1`.
    * @param int|string $maxMemory Memory ceiling of a worker in bytes, or a size
    *        such as `"512M"` (read by `Bytes::parse()`); `0` = none.
    * @param bool $collectors Register the transport and loop-lag probes in each worker.
    * @param array<array-key,mixed> $Listeners Additional listeners (`Configs\Listener`) served under the same master and worker pool.
    *
    * @throws ArgumentCountError When `host`, `port` or `workers` is missing.
    * @throws InvalidArgumentException When `maxRequests` or `maxMemory` is
    *         negative, `maxMemory` is not a size, `jitter` is outside `0`–`1`,
    *         or `Listeners` contains an invalid entry or conflicting `host:port`.
    */
   public function __construct (
      Argument $Named = Argument::Undefined,
      null|string $host = null,
      null|int $port = null,
      null|int $workers = null,
      #[SensitiveParameter] null|array $secure = null,
      null|string $user = null,
      null|string $group = null,
      int $maxRequests = 0,
      float $jitter = 0.1,
      int|string $maxMemory = 0,
      bool $collectors = false,
      array $Listeners = []
   )
   {
      // ? Required — the guard slot forces every parameter to be optional, so
      //   the mandatory ones are enforced here instead of by the engine.
      if ($host === null || $port === null || $workers === null) {
         $Configs = static::class;

         throw new ArgumentCountError(
            "{$Configs} requires the named arguments: host, port, workers."
         );
      }
      $host = trim($host);
      if ($host === '') {
         throw new InvalidArgumentException(
            'host must be a non-empty bind address.'
         );
      }
      if ($port < 0 || $port > 65_535) {
         throw new InvalidArgumentException(
            "port must be between 0 and 65535, {$port} given."
         );
      }
      // ? Recycling — a limit that can never be reached is refused, not ignored
      if ($maxRequests < 0) {
         throw new InvalidArgumentException(
            "maxRequests must be 0 (never recycle) or a positive count, {$maxRequests} given."
         );
      }
      if (is_nan($jitter) || $jitter < 0.0 || $jitter > 1.0) {
         // ! NAN is never interpolated: PHP 8.5 warns on its string coercion
         $given = is_nan($jitter) ? 'NAN' : (string) $jitter;

         throw new InvalidArgumentException(
            "jitter must be a fraction from 0 to 1, {$given} given."
         );
      }
      if (is_string($maxMemory)) {
         // @ A size like "512M"; a malformed one throws InvalidArgumentException
         $maxMemory = Bytes::parse($maxMemory);
      }
      if ($maxMemory < 0) {
         throw new InvalidArgumentException(
            "maxMemory must be 0 (no ceiling) or a positive count of bytes, {$maxMemory} given."
         );
      }

      // ? Additional listeners — exact Listener class for this node and no
      //   conflicting concrete bind addresses (including wildcard overlaps)
      $expected = static::LISTENER;
      $Validated = [];
      /** @var array<int,array<int,string>> $bound Concrete port => normalized bind hosts. */
      $bound = [];
      if ($port > 0) {
         $bound[$port] = [self::normalize($host)];
      }
      foreach ($Listeners as $index => $Listener) {
         if (is_object($Listener) === false || $Listener::class !== $expected) {
            $Configs = static::class;

            throw new InvalidArgumentException(
               "{$Configs} Listeners[{$index}] must be an instance of {$expected}."
            );
         }
         /** @var Listener $Listener */
         $listenerHost = $Listener->host ?? $host;
         $listenerPort = $Listener->port;
         if ($listenerPort > 0) {
            $normalized = self::normalize($listenerHost);
            foreach ($bound[$listenerPort] ?? [] as $existing) {
               if (self::collide($existing, $normalized)) {
                  $Configs = static::class;

                  throw new InvalidArgumentException(
                     "{$Configs} defines conflicting listeners on port {$listenerPort} ({$existing} and {$normalized})."
                  );
               }
            }
            $bound[$listenerPort][] = $normalized;
         }

         $Validated[] = $Listener;
      }

      // * Config
      $this->host = $host;
      $this->port = $port;
      $this->workers = $workers;

      $this->secure = $secure;
      $this->Listeners = $Validated;

      $this->user = $user;
      $this->group = $group;
      // # Recycling
      $this->maxRequests = $maxRequests;
      $this->jitter = $jitter;
      $this->maxMemory = $maxMemory;
      // # Observability
      $this->collectors = $collectors;
   }

   /**
    * Normalize a bind host for collision checks: lowercased, unbracketed,
    * trailing FQDN dots stripped, canonicalized via `inet_pton`/`inet_ntop`
    * for IP literals, and IPv4-mapped IPv6 addresses (`::ffff:a.b.c.d`)
    * unwrapped to their IPv4 form (`a.b.c.d`).
    */
   public static function normalize (string $host): string
   {
      $normalized = strtolower(trim($host));
      if (str_starts_with($normalized, '[') && str_ends_with($normalized, ']')) {
         $normalized = substr($normalized, 1, -1);
      }

      $packed = @inet_pton($normalized);
      if ($packed !== false) {
         // ? Unwrap IPv4-mapped IPv6 literals (`::ffff:a.b.c.d` -> `a.b.c.d`)
         //   so they collide with both their IPv4 equivalent and `0.0.0.0`.
         if (
            strlen($packed) === 16
            && substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xFF\xFF"
         ) {
            $mapped = @inet_ntop(substr($packed, 12));
            if ($mapped !== false) {
               return strtolower($mapped);
            }
         }
         $canonical = @inet_ntop($packed);
         if ($canonical !== false) {
            return strtolower($canonical);
         }
      }

      // @ Strip trailing FQDN dots on hostnames (`localhost.` === `localhost`)
      $trimmed = rtrim($normalized, '.');

      // :
      return $trimmed !== '' ? $trimmed : $normalized;
   }

   /**
    * Whether two normalized bind hosts conflict on the same concrete port.
    *
    * Because `TCP_Server_CLI` binds with `ipv6_v6only = false`, `::` overlaps
    * every IPv6 and IPv4 address; `0.0.0.0` overlaps IPv4 addresses and
    * hostnames, while staying disjoint from pure IPv6 literals.
    */
   public static function collide (string $first, string $second): bool
   {
      if ($first === $second) {
         return true;
      }
      if ($first === '::' || $second === '::') {
         return true;
      }
      if ($first === '0.0.0.0') {
         return str_contains($second, ':') === false || str_starts_with($second, '::ffff:');
      }
      if ($second === '0.0.0.0') {
         return str_contains($first, ':') === false || str_starts_with($first, '::ffff:');
      }

      // :
      return false;
   }
}
