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
 * Deterministic outbound policy refusal reasons produced by `HTTP_Client_CLI`
 * and `HTTP_Client_CLI\Guard`.
 *
 * Only deterministic policy refusals populate `Response::$refusal` (`code = 0`,
 * never retried by `$maxRetries`). Transient DNS, TCP and TLS failures leave
 * `$Response->refusal` as `null`.
 */
enum Reasons: string
{
   /** Resolved IP scope is disallowed by `Guard::$scopes`. */
   case Address = 'address';
   /** Request or redirect authority carries userinfo (`user:pass@`). */
   case Credentials = 'credentials';
   /** HTTPS → HTTP redirect downgrade was refused. */
   case Downgrade = 'downgrade';
   /** Redirect chain exceeded `HTTP_Client_CLI::$maxRedirects`. */
   case Hops = 'hops';
   /** Empty/invalid host, obscure/non-canonical IPv4 form, or disallowed internal hostname. */
   case Host = 'host';
   /** DNS answer mixed public and non-public addresses (or disallowed scopes under fail-closed mixed policy). */
   case Mixed = 'mixed';
   /** Destination port is outside `Guard::$ports`. */
   case Port = 'port';
   /** Redirect refused by `Guard::$Veto`, `HTTP_Client_CLI::$Redirection`, invalid `Location`, non-http(s) scheme, or target length > `TARGET_LIMIT`. */
   case Redirect = 'redirect';
   /** Non-HTTPS scheme refused under `Guard::$secureOnly`. */
   case Scheme = 'scheme';
   /** Public origin or earlier public hop redirected to a non-public address under `Guard::$taint`. */
   case Taint = 'taint';


   /**
    * Map this policy refusal to its human-readable `Response::$status` text.
    *
    * Preserves backward-compatible status strings for standard redirect
    * refusals (`'Too Many Redirects'`, `'Insecure Redirect'`, `'Redirect Refused'`).
    *
    * @param bool $redirect Whether the refusal occurred while evaluating a redirect hop.
    *
    * @return string
    */
   public function describe (bool $redirect = false): string
   {
      // :
      return match ($this) {
         self::Address => 'Address Refused',
         self::Credentials => $redirect ? 'Redirect Refused' : 'Credentials Refused',
         self::Downgrade => 'Insecure Redirect',
         self::Hops => 'Too Many Redirects',
         self::Host => 'Host Refused',
         self::Mixed => 'Mixed Address Refused',
         self::Port => 'Port Refused',
         self::Redirect => 'Redirect Refused',
         self::Scheme => 'Scheme Refused',
         self::Taint => 'Taint Refused',
      };
   }
}
