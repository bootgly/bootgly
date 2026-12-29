<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\IO\Resolver;


/**
 * Routing scope of an IP address, returned by `Resolver::classify()`.
 *
 * `Resolver` classifies; the caller decides which scopes to admit (e.g.
 * `Resolver::classify($IP) === Scopes::Public` for outbound SSRF guards).
 */
enum Scopes
{
   /** Globally routable unicast address (public internet). */
   case Public;
   /** Loopback address (`127.0.0.0/8`, `::1`). */
   case Loopback;
   /**
    * Private or local-network address (RFC 1918 `10/8`, `172.16/12`, `192.168/16`;
    * RFC 6598 shared/CGNAT `100.64/10`; ULA `fc00::/7`; deprecated site-local
    * `fec0::/10`; NAT64 local-use `64:ff9b:1::/48`).
    */
   case Private;
   /** Link-local address (`169.254.0.0/16`, `fe80::/10`). */
   case LinkLocal;
   /** Multicast address (`224.0.0.0/4`, `ff00::/8`). */
   case Multicast;
   /** Unspecified / "this host" address (`0.0.0.0/8`, `::`). */
   case Unspecified;
   /**
    * Reserved, broadcast, documentation, benchmarking, translation or other
    * special-purpose non-public address (`240/4`, `192.88.99/24`, `192.0.0/24`,
    * `192.0.2/24`, `198.18/15`, `198.51.100/24`, `203.0.113/24`, `::/96`,
    * SIIT `::ffff:0:0:0/96`, `100::/64`, `2001::/23`, `2001:db8::/32`,
    * `2002::/16`, `3fff::/20`, `5f00::/16`).
    */
   case Reserved;
}
