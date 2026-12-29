<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard;


/**
 * Immutable snapshot of an outbound HTTP hop passed to `Guard::$Veto` before
 * TCP connect (or before a pooled connection is reused).
 */
final readonly class Hop
{
   // * Config
   /** Canonical lowercased target host (IPv6 without brackets, no trailing dot). */
   public private(set) string $host;
   /** Target destination port (`1..65535`). */
   public private(set) int $port;
   /** Whether this hop uses HTTPS (`true`) or cleartext HTTP (`false`). */
   public private(set) bool $secure;
   /** Request target (origin-form path and optional query, or `*`). */
   public private(set) string $URI;
   /** Effective HTTP method for this hop (`GET`, `POST`, `HEAD`, ...). */
   public private(set) string $method;
   /** Redirect status code that led here (`0` for the initial hop; `301`/`302`/`303`/`307`/`308` for redirects). */
   public private(set) int $code;
   /** Zero-based hop index (`0` for the initial hop; `1..N` for redirect hops). */
   public private(set) int $hop;
   /** `true` for the initial hop and same-origin redirects; `false` for cross-origin redirects. */
   public private(set) bool $same;
   /** Canonical lowercased host of the initial request origin. */
   public private(set) string $originHost;
   /** Port of the initial request origin. */
   public private(set) int $originPort;
   /** Whether the initial request origin used HTTPS. */
   public private(set) bool $originSecure;
   /**
    * Vetted resolved IP address(es) for this hop, or the connected peer IP on pooled reuse.
    *
    * @var array<int,string>
    */
   public private(set) array $addresses;
   /** `true` when every address in `$addresses` classifies as `Scopes::Public`. */
   public private(set) bool $public;


   /**
    * @param string $host Canonical lowercased target host (IPv6 without brackets, no trailing dot).
    * @param int $port Target destination port.
    * @param bool $secure Whether this hop uses HTTPS.
    * @param string $URI Request target path and optional query.
    * @param string $method Effective HTTP method for this hop.
    * @param int $code Redirect status code (`0` for initial hop).
    * @param int $hop Zero-based hop index (`0` for initial hop, `1..N` for redirects).
    * @param bool $same `true` for initial hop and same-origin redirects; `false` for cross-origin redirects.
    * @param string $originHost Canonical lowercased host of the initial request origin.
    * @param int $originPort Port of the initial request origin.
    * @param bool $originSecure Whether the initial request origin used HTTPS.
    * @param array<int,string> $addresses Vetted resolved IP address(es) or connected peer IP.
    * @param bool $public `true` when every address in `$addresses` classifies as `Scopes::Public`.
    */
   public function __construct (
      string $host,
      int $port,
      bool $secure,
      string $URI,
      string $method,
      int $code,
      int $hop,
      bool $same,
      string $originHost,
      int $originPort,
      bool $originSecure,
      array $addresses,
      bool $public
   )
   {
      // * Config
      $this->host = $host;
      $this->port = $port;
      $this->secure = $secure;
      $this->URI = $URI;
      $this->method = $method;
      $this->code = $code;
      $this->hop = $hop;
      $this->same = $same;
      $this->originHost = $originHost;
      $this->originPort = $originPort;
      $this->originSecure = $originSecure;
      $this->addresses = $addresses;
      $this->public = $public;
   }
}
