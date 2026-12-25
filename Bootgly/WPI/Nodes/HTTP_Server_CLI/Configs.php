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


use function array_values;
use function preg_match;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Argument;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs as TCPConfigs;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs\Listener;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs\Matcher;


/**
 * Server configuration of an HTTP Server.
 *
 * Handed to `HTTP_Server_CLI->configure()` alongside `Request\Configs` and
 * `Response\Configs`, in any order.
 *
 * Named arguments only: `$Named` is a guard slot no named call ever fills, so
 * a positional `new Configs('0.0.0.0', 8080, 4)` is rejected by the engine
 * (and flagged by static analysis) before it can silently bind the wrong
 * values.
 */
class Configs extends TCPConfigs
{
   /** @var class-string<Listener> Exact Listener Configs class accepted in `$Listeners`. */
   protected const string LISTENER = Listener::class;

   // * Config
   /** Auto-TLS runtime; mutually exclusive with a manual `secure` context. */
   public private(set) null|AutoTLS $AutoTLS;
   /** Served HTTP protocol mode (`Auto`, `HTTP1`, or `HTTP2`). */
   public private(set) Protocols $protocols;
   /**
    * HTTP/2 support: `false` serves HTTP/1.x only (no ALPN offer, no h2c preface).
    *
    * @deprecated 1.5.0 Use `$protocols` (`Protocols::HTTP1`); removed in 2.0.0.
    */
   public private(set) null|bool $enableHTTP2;
   /** Health endpoint path (e.g. `/health`); `null` keeps it off. */
   public private(set) null|string $health;
   /** Metrics endpoint path (e.g. `/metrics`); `null` keeps it off. */
   public private(set) null|string $metrics;
   /** Who may scrape the metrics endpoint; `null` with `metrics` set = this host's loopback, no token. */
   public private(set) null|Access $Access;
   /** Maximum established connections per worker. */
   public private(set) null|int $maxConnections;
   /** Maximum established connections per client IP. */
   public private(set) null|int $maxConnectionsPerIP;
   /** Selector entries each worker keeps free for its own dependency I/O (see `TCP_Server_CLI::$headroom`). */
   public private(set) null|int $headroom;
   /**
    * Seconds an established connection may stay idle (no completed write, no
    * >= 4 KiB inbound body/DATA progress, and no retained deferred work) before
    * it is closed (`0` disables idle expiration; HTTP/1.1 5 s header, 30 s
    * chunked / 5 s trailer, and 60 s Content-Length / multipart body deadlines
    * remain enforced).
    */
   public private(set) null|int $connectionIdleTimeout;
   // # Memory budget
   /**
    * Worker-wide bytes held between reads, at their allocator footprint —
    * unfinished request bodies (at most half), the route cache (at most a
    * quarter) and pending output share it (see
    * `TCP_Server_CLI::$maxWorkerPendingBytes`). Lowered to half of
    * `memory_limit` at start, with a warning, when it does not fit.
    * `null` keeps the transport default (64 MiB).
    */
   public private(set) null|int $maxWorkerPendingBytes;
   /**
    * Route patterns opting into streamed HTTP/2 request bodies at `HEADERS`
    * time (e.g. `['POST /upload', 'PUT /files/:id<int>', '/ingest/:path*']`).
    * Empty by default so buffered routes pay a single null check.
    *
    * @var array<int, string>
    */
   public private(set) array $streamedRoutes;


   /**
    * @param Argument $Named Guard slot — never pass it; it only rejects positional calls.
    * @param null|array<string,mixed> $secure Secure SSL/TLS Stream Context options.
    * @param null|Protocols $protocols Served HTTP protocol mode (`Protocols::Auto` by default; `Protocols::HTTP1` for HTTP/1.x-only; `Protocols::HTTP2` for HTTP/2-only).
    * @param null|bool $enableHTTP2 Deprecated since 1.5.0 (removed in 2.0.0): use `protocols` instead (`false` maps to `Protocols::HTTP1`).
    * @param int $maxRequests Dispatches after which a worker recycles (`0` = never) — see `TCP_Server_CLI\Configs`.
    * @param float $jitter Spread of each worker's limit, a fraction from `0` to `1`.
    * @param int|string $maxMemory Memory ceiling of a worker in bytes, or a size such as `"512M"`; `0` = none.
    * @param bool $collectors Register the transport and loop-lag probes in each worker — see `TCP_Server_CLI\Configs`. Implied by `metrics`.
    * @param null|string $metrics Path of the built-in metrics endpoint (Prometheus text, e.g. `'/metrics'`), answered before the middleware pipeline to the scrapers `Access` allows; `null` keeps it off. Turns `collectors` on.
    * @param null|Access $Access Who may scrape `metrics` — the socket peers and an optional Bearer token; `null` = this host's loopback addresses, no token.
    * @param array<array-key,mixed> $Listeners Additional HTTP listeners (`HTTP_Server_CLI\Configs\Listener`) served under the same master and worker pool.
    * @param array<array-key,mixed> $streamedRoutes Route patterns that dispatch at HTTP/2 `HEADERS` time with pull-streamed request bodies (`$Request->Body->read()`).
    *
    * @throws InvalidArgumentException When both `secure` and `AutoTLS` are given,
    *         both `protocols` and `enableHTTP2` are given,
    *         a recycling option is out of range (see `TCP_Server_CLI\Configs`),
    *         `metrics` is not an absolute path without query, fragment,
    *         whitespace, empty segment or trailing slash (or equals `health`),
    *         `Access` is given without `metrics`, `Listeners` contains an
    *         invalid entry, conflicting `host:port`, or two distinct `AutoTLS`
    *         instances, or `streamedRoutes` contains an invalid route pattern.
    */
   public function __construct (
      Argument $Named = Argument::Undefined,
      null|string $host = null,
      null|int $port = null,
      null|int $workers = null,
      #[SensitiveParameter] null|array $secure = null,
      null|string $user = null,
      null|string $group = null,
      null|AutoTLS $AutoTLS = null,
      null|Protocols $protocols = null,
      null|bool $enableHTTP2 = null,
      null|string $health = null,
      null|int $maxConnections = null,
      null|int $maxConnectionsPerIP = null,
      null|int $headroom = null,
      null|int $connectionIdleTimeout = null,
      null|int $maxWorkerPendingBytes = null,
      int $maxRequests = 0,
      float $jitter = 0.1,
      int|string $maxMemory = 0,
      bool $collectors = false,
      null|string $metrics = null,
      null|Access $Access = null,
      array $Listeners = [],
      array $streamedRoutes = []
   )
   {
      // ? One TLS source — a manual context and Auto-TLS cannot both own it
      if ($secure !== null && $AutoTLS !== null) {
         $Configs = static::class;

         throw new InvalidArgumentException(
            "{$Configs} accepts either `secure` or `AutoTLS`, never both."
         );
      }

      // ? One protocol selector — `protocols` replaces the deprecated `enableHTTP2`
      if ($protocols !== null && $enableHTTP2 !== null) {
         $Configs = static::class;

         throw new InvalidArgumentException(
            "{$Configs} accepts either `protocols` or the deprecated `enableHTTP2`, never both."
         );
      }

      $Protocols = $protocols ?? ($enableHTTP2 === false ? Protocols::HTTP1 : Protocols::Auto);

      // ? HTTP/2-only mode cannot advertise non-`h2` ALPN tokens
      $alpn = $AutoTLS !== null
         ? ($AutoTLS->options['alpn_protocols'] ?? null)
         : ($secure['alpn_protocols'] ?? null);
      if (
         $Protocols === Protocols::HTTP2
         && $alpn !== null
         && $alpn !== 'h2'
      ) {
         $Configs = static::class;

         throw new InvalidArgumentException(
            "{$Configs} with Protocols::HTTP2 only supports `alpn_protocols` = 'h2'."
         );
      }

      // ? The metrics endpoint is one exact path, apart from health
      if ($metrics !== null) {
         if (preg_match('#\A(?:/[\x21-\x22\x24-\x2E\x30-\x3E\x40-\x7E]+)+\z#', $metrics) !== 1) {
            throw new InvalidArgumentException(
               "`metrics` must be an absolute path without query, fragment, whitespace, empty segment or trailing slash (e.g. '/metrics')."
            );
         }
         if ($metrics === $health) {
            throw new InvalidArgumentException(
               '`metrics` and `health` cannot be the same path.'
            );
         }
      }
      // ? A policy guards an endpoint
      else if ($Access !== null) {
         throw new InvalidArgumentException(
            '`Access` decides who may scrape `metrics`: set `metrics` too.'
         );
      }

      // ? Streamed HTTP/2 route patterns — validated eagerly at config construction
      $validatedRoutes = [];
      if ($streamedRoutes !== []) {
         Matcher::validate($streamedRoutes);
         /** @var list<string> $validatedRoutes */
         $validatedRoutes = array_values($streamedRoutes);
      }

      parent::__construct(
         host: $host,
         port: $port,
         workers: $workers,
         secure: $secure,
         user: $user,
         group: $group,
         maxRequests: $maxRequests,
         jitter: $jitter,
         maxMemory: $maxMemory,
         // ! The endpoint exposes what the collectors register — one switch
         collectors: $collectors || $metrics !== null,
         Listeners: $Listeners
      );

      // ? At most one distinct AutoTLS runtime per server — the same AutoTLS
      //   instance may be shared across multiple TLS listeners, while distinct
      //   instances would require independent ACME helpers and swap state.
      $ActiveAutoTLS = $AutoTLS;
      foreach ($this->Listeners as $Listener) {
         if ($Listener instanceof Listener && $Listener->AutoTLS !== null) {
            if ($ActiveAutoTLS === null) {
               $ActiveAutoTLS = $Listener->AutoTLS;
            }
            else if ($Listener->AutoTLS !== $ActiveAutoTLS) {
               $Configs = static::class;

               throw new InvalidArgumentException(
                  "{$Configs} supports at most one distinct AutoTLS instance across its listeners (reuse the same AutoTLS instance to share one certificate across multiple listeners)."
               );
            }
         }
      }

      // * Config
      $this->AutoTLS = $AutoTLS;

      $this->protocols = $Protocols;
      $this->enableHTTP2 = $enableHTTP2;
      $this->health = $health;
      $this->metrics = $metrics;
      $this->Access = $Access;

      $this->maxConnections = $maxConnections;
      $this->maxConnectionsPerIP = $maxConnectionsPerIP;
      $this->headroom = $headroom;
      $this->connectionIdleTimeout = $connectionIdleTimeout;
      $this->maxWorkerPendingBytes = $maxWorkerPendingBytes;
      $this->streamedRoutes = $validatedRoutes;
   }
}
