<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Client_CLI;


use const FILTER_FLAG_IPV4;
use const FILTER_FLAG_IPV6;
use const FILTER_VALIDATE_IP;
use function count;
use function explode;
use function filter_var;
use function inet_ntop;
use function inet_pton;
use function is_int;
use function is_string;
use function preg_match;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use Closure;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\IO\Resolver;
use Bootgly\ABI\IO\Resolver\Scopes;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard\Hop;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard\Reasons;


/**
 * Outbound SSRF & per-hop redirect guard for `HTTP_Client_CLI`.
 *
 * Enforces fail-closed pre-DNS screening (credentials, scheme, canonical host /
 * internal name policy, destination port), post-DNS IP scope vetting through
 * `Bootgly\ABI\IO\Resolver::classify()` (including mixed-RRset fail-closed
 * refusal and public → non-public redirect taint), and an optional per-hop
 * `$Veto` callback invoked with resolved IP addresses before TCP connect or
 * pooled connection reuse.
 */
class Guard
{
   use Redactable;


   /** Strict RFC 1123 hostname label grammar (ASCII alphanumeric + interior hyphen). */
   private const string LABEL = '/^[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?$/D';
   /** Obscure/non-canonical trailing numeric label (`inet_aton` / WHATWG "ends in a number"). */
   private const string NUMERIC_LABEL = '/^(?:\d+|0x[0-9a-f]*)$/D';

   // * Config
   /**
    * Allowed destination ports (`1..65535`); empty array allows any valid port `1..65535`.
    *
    * @var array<int,int>
    */
   public private(set) array $ports;
   /**
    * Allowed IP routing scopes (`Resolver\Scopes`), non-empty.
    *
    * @var array<int,Scopes>
    */
   public private(set) array $scopes;
   /** Require HTTPS (`secure !== null`) on the initial hop and every redirect hop. */
   public private(set) bool $secureOnly;
   /** Refuse any redirect hop resolving to a non-public IP after an earlier `Scopes::Public` hop. */
   public private(set) bool $taint;
   /**
    * When `false` (fail-closed default), refuse DNS answers mixing public and
    * non-public addresses or containing any disallowed address. When `true`,
    * filter to allowed addresses only (refusing with `Reasons::Address` if none remain).
    */
   public private(set) bool $mixed;
   /**
    * Optional per-hop veto callback `fn (Hop $Hop): bool` invoked before TCP
    * connect (or pooled reuse). Returning anything other than `true`, or
    * throwing, refuses the hop with `Reasons::Redirect`.
    *
    * @var null|Closure(Hop):bool
    */
   #[Secret]
   public private(set) null|Closure $Veto;

   // * Data
   // ...

   // * Metadata
   /** @var array<int,true> */
   private array $portMap;
   /** @var array<string,true> */
   private array $scopeMap;
   private bool $allowLoopback;
   private bool $allowPrivate;


   /**
    * Create an immutable outbound SSRF & redirect guard policy.
    *
    * @param null|array<int,mixed> $ports Allowed destination ports (`1..65535`).
    *    `null` defaults to `[443]` when `$secureOnly === true`, else `[80, 443]`.
    *    Passing `[]` allows any valid port `1..65535`.
    * @param array<int,mixed> $scopes Non-empty list of allowed `Resolver\Scopes` cases.
    * @param bool $secureOnly Require HTTPS on initial hop and every redirect hop.
    * @param bool $taint Refuse public → non-public redirect hops even when `$scopes` allows non-public scopes.
    * @param bool $mixed When `false` (default), fail closed on mixed public/non-public or disallowed DNS answers;
    *    when `true`, filter to allowed addresses only.
    * @param null|callable $Veto Optional `fn (Hop $Hop): bool` per-hop policy callback.
    *
    * @throws InvalidArgumentException On invalid ports or empty/non-`Scopes` `$scopes`.
    */
   public function __construct (
      null|array $ports = null,
      array $scopes = [Scopes::Public],
      bool $secureOnly = false,
      bool $taint = true,
      bool $mixed = false,
      #[SensitiveParameter] null|callable $Veto = null
   )
   {
      // ! Validate and normalize allowed ports
      $resolvedPorts = [];
      $portMap = [];
      if ($ports === null) {
         $resolvedPorts = $secureOnly ? [443] : [80, 443];
         foreach ($resolvedPorts as $port) {
            $portMap[$port] = true;
         }
      }
      else {
         foreach ($ports as $port) {
            if (is_int($port) === false || $port < 1 || $port > 65535) {
               throw new InvalidArgumentException('Guard $ports entries must be integers in the range 1..65535.');
            }
            if (isSet($portMap[$port]) === false) {
               $portMap[$port] = true;
               $resolvedPorts[] = $port;
            }
         }
      }

      // ! Validate and normalize allowed IP routing scopes
      if ($scopes === []) {
         throw new InvalidArgumentException('Guard $scopes must be a non-empty list of Resolver\\Scopes cases.');
      }
      $resolvedScopes = [];
      $scopeMap = [];
      foreach ($scopes as $Scope) {
         if ($Scope instanceof Scopes === false) {
            throw new InvalidArgumentException('Guard $scopes entries must be instances of Bootgly\\ABI\\IO\\Resolver\\Scopes.');
         }
         if (isSet($scopeMap[$Scope->name]) === false) {
            $scopeMap[$Scope->name] = true;
            $resolvedScopes[] = $Scope;
         }
      }

      // * Config
      $this->ports = $resolvedPorts;
      $this->scopes = $resolvedScopes;
      $this->secureOnly = $secureOnly;
      $this->taint = $taint;
      $this->mixed = $mixed;
      $this->Veto = $Veto === null
         ? null
         : ($Veto instanceof Closure ? $Veto : Closure::fromCallable($Veto));

      // * Metadata
      $this->portMap = $portMap;
      $this->scopeMap = $scopeMap;
      $this->allowLoopback = isSet($scopeMap[Scopes::Loopback->name]);
      $this->allowPrivate = isSet($scopeMap[Scopes::Private->name]);
   }

   /**
    * Pre-DNS validation of a candidate destination (credentials, scheme, host, port).
    *
    * Runs before any DNS query or socket creation on both initial requests and
    * redirect hops. Canonical IP literals (`127.0.0.1`, `::1`, `[::1]`) bypass
    * hostname rules and proceed to post-DNS `vet()`. Non-canonical/obscure IPv4
    * forms (`2130706433`, `0177.0.0.1`, `0x7f.1`, `127.1`) are always refused
    * with `Reasons::Host`.
    *
    * @param string $host Raw destination host (may be bracketed IPv6 or FQDN with trailing dot).
    * @param int $port Destination port.
    * @param bool $secure Whether the destination uses HTTPS.
    * @param bool $credentials Whether authority userinfo was present in the URL.
    *
    * @return null|Reasons `null` when allowed to proceed to DNS/vetting; otherwise the deterministic refusal reason.
    */
   public function screen (
      string $host,
      int $port,
      bool $secure,
      bool $credentials = false
   ): null|Reasons
   {
      // ? 1. Authority credentials are always forbidden
      if ($credentials || str_contains($host, '@')) {
         return Reasons::Credentials;
      }

      // ? 2. Scheme policy
      if ($this->secureOnly && $secure === false) {
         return Reasons::Scheme;
      }

      // ? 3. Host validity, obscure IPv4 rejection, and internal hostname policy
      $HostRefusal = $this->check($host);
      if ($HostRefusal !== null) {
         return $HostRefusal;
      }

      // ? 4. Destination port policy
      if ($port < 1 || $port > 65535 || ($this->portMap !== [] && isSet($this->portMap[$port]) === false)) {
         return Reasons::Port;
      }

      // :
      return null;
   }

   /**
    * Vet resolved canonical IP addresses against `$scopes`, `$mixed` and `$taint`.
    *
    * Returns `[null, $admitted, $public]` when the hop may proceed (`$public`
    * is `true` iff every admitted address classifies as `Scopes::Public`), or
    * `[Reasons, [], false]` on deterministic policy refusal.
    *
    * @param list<string> $addresses Canonical IP literals returned by `$Resolution` (or connected peer IP).
    * @param bool $tainted Whether an earlier hop in this request chain answered from a `Scopes::Public` IP.
    *
    * @return array{0:null|Reasons,1:list<string>,2:bool}
    */
   public function vet (array $addresses, bool $tainted = false): array
   {
      // ? Nothing to admit
      if ($addresses === []) {
         return [Reasons::Address, [], false];
      }

      // @ Classify every resolved address once
      $scopeAllowed = [];
      $publicMap = [];
      $hasPublic = false;
      $hasNonPublic = false;

      foreach ($addresses as $address) {
         $Scope = $this->classify($address);
         $isPublic = $Scope === Scopes::Public;

         if ($isPublic) {
            $hasPublic = true;
         }
         else {
            $hasNonPublic = true;
         }

         if ($Scope !== null && isSet($this->scopeMap[$Scope->name])) {
            $scopeAllowed[] = $address;
            $publicMap[$address] = $isPublic;
         }
      }

      // ? Zero addresses in any allowed scope
      if ($scopeAllowed === []) {
         return [Reasons::Address, [], false];
      }

      // ? Fail-closed mixed policy: refuse mixed public + non-public sets (even when
      //   both scopes are in `$scopes`) AND refuse any set containing a disallowed scope
      if ($this->mixed === false && (($hasPublic && $hasNonPublic) || count($scopeAllowed) < count($addresses))) {
         return [Reasons::Mixed, [], false];
      }

      // @ Enforce public → non-public redirect taint
      $admitted = $scopeAllowed;
      if ($this->taint && $tainted) {
         $publicOnly = [];
         foreach ($admitted as $address) {
            if ($publicMap[$address]) {
               $publicOnly[] = $address;
            }
         }
         if ($publicOnly === []) {
            return [Reasons::Taint, [], false];
         }
         $admitted = $publicOnly;
      }

      // ! True iff every admitted address is `Scopes::Public`
      $allPublic = true;
      foreach ($admitted as $address) {
         if ($publicMap[$address] === false) {
            $allPublic = false;
            break;
         }
      }

      // :
      return [null, $admitted, $allPublic];
   }

   /**
    * Invoke the optional per-hop `$Veto` callback fail-closed.
    *
    * Returns `true` when no `$Veto` is set or `$Veto($Hop)` returns strict `true`.
    * Any other return value or thrown `Throwable` refuses the hop (`false`).
    *
    * @param Hop $Hop Immutable hop snapshot (includes vetted resolved IP addresses).
    *
    * @return bool
    */
   public function approve (Hop $Hop): bool
   {
      if ($this->Veto === null) {
         return true;
      }

      try {
         return ($this->Veto)($Hop) === true;
      }
      catch (Throwable) {
         return false;
      }
   }

   /**
    * Check whether a connected peer IP address classifies as `Scopes::Public`
    * (used to arm per-request redirect taint).
    *
    * @param string $IP Canonical IPv4 or IPv6 literal.
    *
    * @return bool
    */
   public function probe (string $IP): bool
   {
      // :
      return $this->classify($IP) === Scopes::Public;
   }

   /**
    * Canonicalize a destination host for `Hop::$host` / `Hop::$originHost`:
    * lowercased, IPv6 without brackets in shortest form, no trailing dot.
    *
    * @param string $host Raw or configured host string.
    *
    * @return string
    */
   public static function normalize (string $host): string
   {
      if ($host === '') {
         return '';
      }

      $candidate = $host;
      if (str_starts_with($candidate, '[') && str_ends_with($candidate, ']')) {
         $candidate = substr($candidate, 1, -1);
      }

      if (str_contains($candidate, ':') && str_contains($candidate, '%') === false) {
         $packed = filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false
            ? false
            : @inet_pton($candidate);
         $canonical = $packed === false ? false : inet_ntop($packed);
         if (is_string($canonical)) {
            return $canonical;
         }
      }

      $lower = strtolower($candidate);

      // :
      return str_ends_with($lower, '.') ? substr($lower, 0, -1) : $lower;
   }

   /**
    * Classify a canonical IP literal into its routing scope (`Resolver\Scopes`).
    *
    * Delegates to `Bootgly\ABI\IO\Resolver::classify()`. Overridable by a
    * subclass in tests to model public origins on loopback without adding
    * production configuration knobs; NAT64 well-known prefix literals
    * (`64:ff9b::/96`) forward their embedded IPv4 address through this method.
    *
    * @param string $IP Canonical IPv4 or IPv6 literal.
    *
    * @return null|Scopes
    */
   protected function classify (string $IP): null|Scopes
   {
      $embedded = Resolver::unwrap($IP);
      if ($embedded !== null) {
         return $this->classify($embedded);
      }

      // :
      return Resolver::classify($IP);
   }

   /**
    * Validate host syntax, reject obscure/non-canonical IPv4 forms, and enforce
    * internal hostname policy (`localhost`, `*.localhost`, `*.local`, `*.internal`,
    * single-label names).
    *
    * @param string $host Raw destination host.
    *
    * @return null|Reasons `null` when valid; `Reasons::Host` when refused.
    */
   private function check (string $host): null|Reasons
   {
      // ? Empty, NUL byte, or oversized host
      if ($host === '' || str_contains($host, "\0") || strlen($host) > 255) {
         return Reasons::Host;
      }

      // # Bracketed IPv6 literal (`[::1]`, `[::ffff:127.0.0.1]`) — no bracketed IPv4 or zone IDs
      if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
         $inner = substr($host, 1, -1);
         if (
            str_contains($inner, ':') === false
            || str_contains($inner, '%')
            || filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false
         ) {
            return Reasons::Host;
         }

         return null;
      }

      // ? Stray brackets are never valid
      if (str_contains($host, '[') || str_contains($host, ']')) {
         return Reasons::Host;
      }

      // # Bare IPv6 literal (`::1`, `2001:db8::1`) — zone IDs and host:port strings refused
      if (str_contains($host, ':')) {
         if (str_contains($host, '%') || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return Reasons::Host;
         }

         return null;
      }

      $lower = strtolower($host);

      // # Canonical dotted-quad IPv4 literal (no trailing dot, no leading zeros) —
      //   bypasses hostname rules and goes straight to post-DNS `Resolver::classify()`
      if (str_ends_with($lower, '.') === false && filter_var($lower, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
         return null;
      }

      // ! Strip at most one trailing FQDN root dot and validate DNS label grammar
      $stripped = str_ends_with($lower, '.') ? substr($lower, 0, -1) : $lower;
      if ($stripped === '' || strlen($stripped) > 253) {
         return Reasons::Host;
      }

      $labels = explode('.', $stripped);
      $last = '';
      foreach ($labels as $label) {
         if ($label === '' || strlen($label) > 63 || preg_match(self::LABEL, $label) !== 1) {
            return Reasons::Host;
         }
         $last = $label;
      }

      // ? Non-canonical / obscure IPv4 forms (`2130706433`, `0177.0.0.1`, `0x7f.1`,
      //   `127.1`, `127.0.1`, `127.0.0.1.`, `0x7f000001`, `127.00.0.1`) and numeric
      //   TLDs are ALWAYS refused regardless of `$scopes`
      if (preg_match(self::NUMERIC_LABEL, $last) === 1) {
         return Reasons::Host;
      }

      // ? `localhost` / `*.localhost` require `Scopes::Loopback`
      if ($stripped === 'localhost' || str_ends_with($stripped, '.localhost')) {
         return $this->allowLoopback ? null : Reasons::Host;
      }

      // ? `*.local`, `*.internal`, and single-label hostnames require `Scopes::Private`
      if (
         $stripped === 'local'
         || str_ends_with($stripped, '.local')
         || $stripped === 'internal'
         || str_ends_with($stripped, '.internal')
         || str_contains($stripped, '.') === false
      ) {
         return $this->allowPrivate ? null : Reasons::Host;
      }

      // :
      return null;
   }
}
