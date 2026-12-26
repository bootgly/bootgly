<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\IO;


use const DNS_AAAA;
use const FILTER_FLAG_GLOBAL_RANGE;
use const FILTER_VALIDATE_IP;
use const PHP_OS_FAMILY;
use const PREG_SPLIT_NO_EMPTY;
use const SOCK_STREAM;
use function array_unique;
use function array_values;
use function dns_get_record;
use function explode;
use function file_get_contents;
use function filesize;
use function filter_var;
use function function_exists;
use function gethostbynamel;
use function inet_ntop;
use function inet_pton;
use function is_array;
use function is_string;
use function ord;
use function preg_match;
use function preg_replace;
use function preg_split;
use function rtrim;
use function socket_addrinfo_explain;
use function socket_addrinfo_lookup;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strpbrk;
use function strtolower;
use function substr;
use function trim;
use Closure;
use Throwable;

use Bootgly\ABI\IO\Resolver\Scopes;


/**
 * The system's blocking name resolver: a host name to its IP addresses,
 * synchronously, through the resolver PHP itself dials with.
 *
 * One ladder: an IP literal needs no lookup (returned canonical, an
 * IPv4-mapped IPv6 address as its IPv4 address); a name goes to
 * `getaddrinfo()` (ext-sockets), or without ext-sockets to the system's IPv4
 * answers (hosts file included) followed by the name's DNS AAAA records.
 * Every call blocks until the system answers: inside a server worker, a
 * non-blocking resolver belongs on the worker's reactor instead.
 *
 * It only resolves and classifies — whether an address may be dialed (loopback,
 * private, reserved ranges) is the caller's policy (`Resolver::classify()`).
 */
final class Resolver
{
   /** 96-bit well-known NAT64 prefix (`64:ff9b::/96`, RFC 6052). */
   private const string NAT64_PREFIX = "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00";

   // * Data
   /**
    * Stand-in for `getaddrinfo()`, answering in `socket_addrinfo_explain()`'s
    * shape; `null` for the real one (when ext-sockets is loaded); `false` for none.
    * @var false|null|Closure(string): (false|array<int,mixed>)
    */
   private false|null|Closure $Lookup;
   /**
    * Stand-in for the system's IPv4 answers (`gethostbynamel()`); `null` for the real one.
    * @var null|Closure(string): (false|array<int,mixed>)
    */
   private null|Closure $List;
   /**
    * Stand-in for the DNS AAAA records of an absolute name (`dns_get_record()`'s
    * shape); `null` for the real one.
    * @var null|Closure(string): (false|array<int,mixed>)
    */
   private null|Closure $Query;
   /**
    * Path of `nsswitch.conf` (whether an mDNS source answers `*.local`), or `null` for none.
    */
   private null|string $nsswitch;


   /**
    * Create a resolver of the system's resolver — or of the given sources,
    * each one a stand-in for the PHP function it names.
    *
    * The real sources are bound at each lookup, never stored: a resolver of
    * the system's resolver serializes.
    *
    * @param false|null|Closure $Lookup `getaddrinfo()` (`socket_addrinfo_lookup()` + `socket_addrinfo_explain()`):
    *    `null` for the real one when ext-sockets is loaded; `false` to resolve without it.
    * @param null|Closure $List `gethostbynamel()`; `null` for the real one.
    * @param null|Closure $Query `dns_get_record($name, DNS_AAAA)` for an absolute name; `null` for the real one.
    * @param null|string $nsswitch `nsswitch.conf`, read without ext-sockets to tell whether an mDNS
    *    source answers `*.local` names; `null` for none (they are plain DNS names). A missing file
    *    counts as one on macOS (which has none and answers `*.local` over mDNS), as none elsewhere.
    */
   public function __construct (
      false|null|Closure $Lookup = null,
      null|Closure $List = null,
      null|Closure $Query = null,
      null|string $nsswitch = '/etc/nsswitch.conf'
   )
   {
      // * Data
      $this->Lookup = $Lookup;
      $this->List = $List;
      $this->Query = $Query;
      $this->nsswitch = $nsswitch;
   }

   /**
    * Canonicalize an IP literal: IPv4 dotted quad, or IPv6 in its shortest
    * form; an IPv4-mapped IPv6 address becomes the IPv4 address it carries.
    *
    * @param string $IP An IPv4 or IPv6 literal, an IPv6 one without brackets or zone.
    *
    * @return null|string The canonical literal; `null` when `$IP` is not one.
    */
   public static function normalize (string $IP): null|string
   {
      // ? A NUL byte is never part of a literal
      if (str_contains($IP, "\0")) {
         return null;
      }

      $packed = @inet_pton($IP);
      if ($packed === false) {
         return null;
      }
      // ! An IPv4-mapped IPv6 address (`::ffff:0:0/96`) is its IPv4 address
      if (
         strlen($packed) === 16
         && substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff"
      ) {
         $packed = substr($packed, 12);
      }

      $normalized = inet_ntop($packed);

      // :
      return is_string($normalized) ? $normalized : null;
   }

   /**
    * Extract the embedded IPv4 address from a NAT64 well-known prefix
    * (`64:ff9b::/96`, RFC 6052) literal, or return `null` for any other input.
    *
    * Shares the NAT64 prefix check with `classify()` for callers whose custom
    * IPv4 policies (such as subclass `permit()` overrides) must apply equally
    * to NAT64-translated addresses.
    *
    * @param string $IP An IP literal (IPv6 without brackets or zone).
    *
    * @return null|string Canonical embedded IPv4 dotted quad, or `null`.
    */
   public static function unwrap (string $IP): null|string
   {
      $address = self::normalize($IP);
      $packed = $address === null ? false : @inet_pton($address);
      if (
         $packed === false
         || strlen($packed) !== 16
         || substr($packed, 0, 12) !== self::NAT64_PREFIX
      ) {
         return null;
      }

      $embedded = inet_ntop(substr($packed, 12));

      // :
      return is_string($embedded) ? $embedded : null;
   }

   /**
    * Classify an IP literal into its routing scope (`Resolver\Scopes`).
    *
    * Normalizes first via `normalize()` (so an IPv4-mapped IPv6 address is
    * classified as the IPv4 address it carries, and non-literals — names,
    * brackets, zone identifiers, legacy numeric forms, NUL bytes — return
    * `null`). An address in the NAT64 well-known prefix (`64:ff9b::/96`) is
    * classified by its embedded IPv4 address; a network-specific NAT64 prefix
    * is not recognized.
    *
    * Callers enforcing a public-only outbound SSRF boundary check
    * `Resolver::classify($IP) === Scopes::Public`.
    *
    * @param string $IP An IPv4 or IPv6 literal, an IPv6 one without brackets or zone.
    *
    * @return null|Scopes The routing scope; `null` when `$IP` is not a valid literal.
    */
   public static function classify (string $IP): null|Scopes
   {
      $address = self::normalize($IP);
      $packed = $address === null ? false : @inet_pton($address);
      if ($address === null || $packed === false) {
         return null;
      }

      $first = ord($packed[0]);
      $second = ord($packed[1]);

      if (strlen($packed) === 4) {
         // ? `0.0.0.0/8` — "This host on this network" (RFC 1122)
         if ($first === 0) {
            return Scopes::Unspecified;
         }
         // ? `127.0.0.0/8` — Loopback
         if ($first === 127) {
            return Scopes::Loopback;
         }
         // ? `169.254.0.0/16` — Link-Local
         if ($first === 169 && $second === 254) {
            return Scopes::LinkLocal;
         }
         // ? RFC 1918 private (`10/8`, `172.16/12`, `192.168/16`) and CGNAT (`100.64/10`)
         if (
            $first === 10
            || ($first === 172 && ($second & 0xf0) === 16)
            || ($first === 192 && $second === 168)
            || ($first === 100 && ($second & 0xc0) === 64)
         ) {
            return Scopes::Private;
         }
         // ? `224.0.0.0/4` — Multicast
         if ($first >= 224 && $first <= 239) {
            return Scopes::Multicast;
         }
         // ? `240.0.0.0/4` (Reserved + Broadcast) and 6to4 relay anycast `192.88.99.0/24`
         if ($first >= 240 || substr($packed, 0, 3) === "\xc0\x58\x63") {
            return Scopes::Reserved;
         }
      }
      else {
         // ? `::` — Unspecified
         if ($packed === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00") {
            return Scopes::Unspecified;
         }
         // ? `::1` — Loopback
         if ($packed === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x01") {
            return Scopes::Loopback;
         }
         // ?: NAT64 well-known prefix `64:ff9b::/96` — classify the embedded IPv4 address
         if (substr($packed, 0, 12) === self::NAT64_PREFIX) {
            $embedded = inet_ntop(substr($packed, 12));

            return is_string($embedded) ? self::classify($embedded) : null;
         }
         // ? `ff00::/8` — Multicast
         if ($first === 255) {
            return Scopes::Multicast;
         }
         // ? `fe80::/10` — Link-Local
         if ($first === 0xfe && ($second & 0xc0) === 0x80) {
            return Scopes::LinkLocal;
         }
         // ? ULA `fc00::/7`, deprecated site-local `fec0::/10`, NAT64 local-use `64:ff9b:1::/48`
         if (
            ($first & 0xfe) === 0xfc
            || ($first === 0xfe && ($second & 0xc0) === 0xc0)
            || substr($packed, 0, 6) === "\x00\x64\xff\x9b\x00\x01"
         ) {
            return Scopes::Private;
         }
         // ? `::/96` (IPv4-compatible), SIIT `::ffff:0:0:0/96`, documentation `3fff::/20`, SRv6 `5f00::/16`
         if (
            substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00"
            || substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff\x00\x00"
            || ($first === 0x3f && $second === 0xff && (ord($packed[2]) & 0xf0) === 0)
            || ($first === 0x5f && $second === 0x00)
         ) {
            return Scopes::Reserved;
         }
      }

      // :
      // @phpstan-ignore notIdentical.alwaysTrue (GLOBAL_RANGE is narrower than valid-IP)
      return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false
         ? Scopes::Public
         : Scopes::Reserved;
   }

   /**
    * Resolve a host to its canonical IP addresses — blocking until the
    * system answers.
    *
    * An IP literal is returned canonical without a lookup. A name goes to
    * `getaddrinfo()` when ext-sockets is loaded — its answer is final, a
    * failed lookup never falls back. Without ext-sockets: the system's IPv4
    * answers (hosts file included) first, then the name's DNS AAAA records,
    * asked for the absolute name (no search list) and never for `localhost`,
    * a `*.localhost` name, or a `*.local` name when `nsswitch.conf` lists an
    * mDNS source (`mdns*`, `resolve`) before `dns` (multicast DNS answers
    * those, RFC 6762; asking unicast DNS leaks the name). `invalid` and
    * `*.invalid` (RFC 6761) resolve to nothing, without a lookup — not even
    * the hosts file.
    *
    * @param string $host A name (a terminal dot kept: no search list) or an IP literal (IPv6 without brackets).
    *
    * @return null|array<int,string> The canonical addresses in resolver order, each once; `[]` when
    *    nothing resolves (also an empty name, one longer than 253 characters, one holding a NUL byte,
    *    `%`, `[` or `]`, or `invalid` / `*.invalid` — refused without a lookup); `null` when an answer
    *    is not an IP address (void).
    */
   public function resolve (string $host): null|array
   {
      // ? An IP literal needs no lookup
      $literal = self::normalize($host);
      if ($literal !== null) {
         return [$literal];
      }

      // ? A host no resolver should be asked about
      if (
         $host === ''
         || strlen(str_ends_with($host, '.') ? substr($host, 0, -1) : $host) > 253
         || strpbrk($host, "\0%[]") !== false
      ) {
         return [];
      }

      // ? A special-use name that never resolves (RFC 6761 §6.4): no lookup
      $name = strtolower(rtrim($host, '.'));
      if ($name === 'invalid' || str_ends_with($name, '.invalid')) {
         return [];
      }

      // ! The sources — `SOCK_STREAM` is read only inside the real
      //   getaddrinfo, which exists only with ext-sockets
      $Lookup = $this->Lookup ?? (
         function_exists('socket_addrinfo_lookup')
            ? static function (string $host): false|array {
               try {
                  $AddressInfos = @socket_addrinfo_lookup($host, null, [
                     'ai_socktype' => SOCK_STREAM,
                  ]);
                  if (is_array($AddressInfos) === false) {
                     return false;
                  }

                  $answers = [];
                  foreach ($AddressInfos as $AddressInfo) {
                     $answers[] = socket_addrinfo_explain($AddressInfo);
                  }

                  return $answers;
               }
               catch (Throwable) {
                  return false;
               }
            }
            : false
      );

      // @ The system resolver — the one PHP's own dial would have used
      $answers = [];
      if ($Lookup !== false) {
         $infos = $Lookup($host);
         foreach (is_array($infos) ? $infos : [] as $info) {
            $socket = is_array($info) ? ($info['ai_addr'] ?? null) : null;
            $IP = is_array($socket)
               ? ($socket['sin_addr'] ?? ($socket['sin6_addr'] ?? null))
               : null;
            if (is_string($IP)) {
               $answers[] = $IP;
            }
         }
      }
      // ! Without ext-sockets: the IPv4 answers (hosts file included) first,
      //   then the DNS AAAA records of the absolute name — never `localhost`
      else {
         $List = $this->List ?? static function (string $host): false|array {
            try {
               return @gethostbynamel($host);
            }
            catch (Throwable) {
               return false;
            }
         };
         $IPv4 = $List($host);
         foreach (is_array($IPv4) ? $IPv4 : [] as $IP) {
            $answers[] = $IP;
         }

         // ? Never for a loopback name, nor for an mDNS one: the system's
         //   IPv4 answer above already went through its multicast source
         $local = $name === 'local' || str_ends_with($name, '.local');
         if (
            $name !== '' && $name !== 'localhost' && str_ends_with($name, '.localhost') === false
            && ($local === false || self::detect($this->nsswitch) === false)
         ) {
            $Query = $this->Query ?? static function (string $name): false|array {
               try {
                  return @dns_get_record($name, DNS_AAAA);
               }
               catch (Throwable) {
                  return false;
               }
            };
            $records = $Query("{$name}.");
            foreach (is_array($records) ? $records : [] as $record) {
               $IP = is_array($record) ? ($record['ipv6'] ?? null) : null;
               if (is_string($IP)) {
                  $answers[] = $IP;
               }
            }
         }
      }

      // ! An answer that is not an address voids the whole lookup
      $addresses = [];
      foreach ($answers as $IP) {
         $address = is_string($IP) ? self::normalize($IP) : null;
         if ($address === null) {
            return null;
         }
         $addresses[] = $address;
      }

      // :
      return array_values(array_unique($addresses));
   }

   /**
    * Detect an mDNS source (`mdns*`, `resolve`) before `dns` in `nsswitch.conf`'s `hosts:` line.
    */
   private static function detect (null|string $path): bool
   {
      // ? No file, or one too large to be a configuration
      if ($path === null) {
         return false;
      }
      $size = @filesize($path);
      // ? A missing one: macOS has none, and its resolver answers `*.local` over mDNS
      if ($size === false) {
         return PHP_OS_FAMILY === 'Darwin';
      }
      if ($size > 65_536) {
         return false;
      }
      $contents = @file_get_contents($path);
      if ($contents === false) {
         return false;
      }

      // @@ The last `hosts:` line wins; `[STATUS=action]` items do not count
      $sources = [];
      foreach (explode("\n", $contents) as $line) {
         $line = trim(preg_replace('/#.*$/', '', $line) ?? '');
         if (preg_match('/^hosts\s*:(.*)$/D', $line, $match) !== 1) {
            continue;
         }
         $list = preg_replace('/\[[^\]]*\]/', ' ', $match[1]) ?? '';
         $sources = preg_split('/\s+/', strtolower(trim($list)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
      }

      // :
      foreach ($sources as $source) {
         if ($source === 'dns') {
            return false;
         }
         if (str_starts_with($source, 'mdns') || $source === 'resolve') {
            return true;
         }
      }

      return false;
   }
}
