<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;


use function is_string;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Argument;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs\Listener as TCPListener;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;


/**
 * Configuration of an additional listener on an HTTP Server.
 *
 * Passed in `HTTP_Server_CLI\Configs(Listeners: [new Listener(...)])` so one
 * HTTP server serves several ports simultaneously (for example plain HTTP,
 * HTTPS with HTTP/1.1 or HTTP/2 ALPN, and cleartext h2c) under one master and
 * one worker pool.
 *
 * Named arguments only: `$Named` is a guard slot no named call ever fills.
 */
class Listener extends TCPListener
{
   // * Config
   /** Auto-TLS runtime; mutually exclusive with a manual `secure` context. */
   public private(set) null|AutoTLS $AutoTLS;
   /** Served HTTP protocol mode (`Auto`, `HTTP1`, or `HTTP2`). */
   public private(set) Protocols $protocols;
   /**
    * Built-in health endpoint on this listener: `null` inherits the server's
    * `Configs::$health`, `false` disables it on this listener, and a path
    * string (e.g. `'/health'`) exposes it at that exact path on this listener.
    */
   public private(set) null|false|string $health;


   /**
    * @param Argument $Named Guard slot — never pass it; it only rejects positional calls.
    * @param null|string $host Bind address; `null` inherits the server's primary `host`.
    * @param null|int $port Port number to bind (`0`–`65535`).
    * @param null|array<string,mixed> $secure Secure SSL/TLS Stream Context options.
    * @param null|AutoTLS $AutoTLS Auto-TLS runtime; mutually exclusive with `secure`.
    * @param Protocols $protocols Served HTTP protocol mode (`Auto`, `HTTP1`, or `HTTP2`).
    * @param null|false|string $health Health endpoint override (`null` inherits server `health`, `false` disables on this listener, string sets path).
    *
    * @throws InvalidArgumentException When both `secure` and `AutoTLS` are given,
    *         when `protocols` is `Protocols::HTTP2` with a non-`h2` `alpn_protocols`,
    *         when `health` is an empty or non-absolute string path,
    *         or when `host`/`port` is invalid.
    */
   public function __construct (
      Argument $Named = Argument::Undefined,
      null|string $host = null,
      null|int $port = null,
      #[SensitiveParameter] null|array $secure = null,
      null|AutoTLS $AutoTLS = null,
      Protocols $protocols = Protocols::Auto,
      null|false|string $health = null
   )
   {
      // ? One TLS source — a manual context and Auto-TLS cannot both own it
      if ($secure !== null && $AutoTLS !== null) {
         $Listener = static::class;

         throw new InvalidArgumentException(
            "{$Listener} accepts either `secure` or `AutoTLS`, never both."
         );
      }

      // ? HTTP/2-only mode cannot advertise non-`h2` ALPN tokens
      $alpn = $AutoTLS !== null
         ? ($AutoTLS->options['alpn_protocols'] ?? null)
         : ($secure['alpn_protocols'] ?? null);
      if (
         $protocols === Protocols::HTTP2
         && $alpn !== null
         && $alpn !== 'h2'
      ) {
         $Listener = static::class;

         throw new InvalidArgumentException(
            "{$Listener} with Protocols::HTTP2 only supports `alpn_protocols` = 'h2'."
         );
      }

      // ? A listener-specific health path must be an absolute path
      if (is_string($health) && ($health === '' || $health[0] !== '/')) {
         throw new InvalidArgumentException(
            "`health` must be an absolute path starting with '/', false to disable, or null to inherit."
         );
      }

      parent::__construct(
         host: $host,
         port: $port,
         secure: $secure
      );

      // * Config
      $this->AutoTLS = $AutoTLS;
      $this->protocols = $protocols;
      $this->health = $health;
   }
}
