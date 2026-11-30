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


use function chr;
use function ctype_digit;
use function hash;
use function hash_equals;
use function inet_pton;
use function intdiv;
use function ord;
use function preg_match;
use function str_pad;
use function str_repeat;
use function strcmp;
use function strlen;
use function strpos;
use function substr;
use function trim;
use function usort;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;


/**
 * Who may scrape the built-in metrics endpoint (`Configs(metrics:)`).
 *
 * The endpoint is answered before the middleware pipeline, so `TrustedProxy`
 * has not run: the policy sees the **socket peer**, never an address a client
 * wrote in a header. A scrape is allowed when the peer falls inside `allow`
 * (by default this host's loopback addresses) **and**, when a `token` is set,
 * the request carries it as a Bearer credential. A request that carries a
 * forwarding header (`Forwarded`, `X-Forwarded-For`, `X-Real-IP`, `Via`) came
 * through a proxy — whose own address is the peer — so it is allowed only with
 * the token: behind a reverse proxy, allow the proxy's address and set a token.
 *
 * A policy that lets every address scrape (the whole IPv4 or the whole IPv6
 * space, however the ranges are split) without a token is refused here, when
 * the server is configured.
 */
class Access
{
   use Redactable;


   // * Config
   /** @var array<int,string> IP literals and CIDR ranges of the socket peers that may scrape. */
   public private(set) array $allow;

   // * Data
   /** The Bearer token a scrape must carry; `null` = none required (address only). */
   #[Secret]
   protected null|string $token;

   // * Metadata
   /** The shortest token accepted. */
   public const int LENGTH = 32;
   /** @var array<int,array{string,string}> Packed `[network, mask]` pairs, family-sized. */
   private array $ranges;
   /** Whether a scrape must carry a token. */
   public bool $guarded {
      get => $this->token !== null;
   }


   /**
    * @param array<int,string> $allow IP literals (`10.0.0.8`, implied `/32` | `/128`) and CIDR ranges (`10.0.0.0/8`, `fd00::/8`) of the socket peers that may scrape. Replaces the default, this host's loopback addresses.
    * @param null|string $token The Bearer token every scrape must carry (an RFC 6750 `b64token` of at least `LENGTH` characters); `null` requires none.
    *
    * @throws InvalidArgumentException When `allow` is empty or holds an entry that is not an IP literal or a CIDR range, when `token` is not a `b64token` of at least `LENGTH` characters, or when the ranges cover every IPv4 or every IPv6 address and no token is set.
    */
   public function __construct (
      array $allow = ['127.0.0.0/8', '::1'],
      #[SensitiveParameter] null|string $token = null
   )
   {
      // ? Nobody could ever scrape — a configuration bug, said at boot
      if ($allow === []) {
         throw new InvalidArgumentException(
            'Access: `allow` is empty — no address could scrape the metrics endpoint.'
         );
      }
      // ? A credential the Authorization header can carry as is (RFC 6750
      //   §2.1), long enough that no scraper can guess it: the endpoint runs
      //   before any rate limit
      if (
         $token !== null
         && (
            strlen($token) < self::LENGTH
            || preg_match('/\A[A-Za-z0-9\-._~+\/]+=*\z/', $token) !== 1
         )
      ) {
         $length = self::LENGTH;
         throw new InvalidArgumentException(
            "Access: `token` must be an RFC 6750 b64token (letters, digits, `-._~+/`, trailing `=`) of at least {$length} characters — e.g. bin2hex(random_bytes(32))."
         );
      }

      // * Config
      $this->allow = [];
      // * Data
      $this->token = $token;
      // * Metadata
      $this->ranges = [];

      // @@ Compile every entry — a malformed one fails at boot
      foreach ($allow as $entry) {
         $this->allow[] = $entry;
         $this->ranges[] = self::parse($entry);
      }

      // ? Every address without a token is no policy at all
      if ($token === null && ($this->cover(4) || $this->cover(16))) {
         throw new InvalidArgumentException(
            'Access: `allow` covers every IPv4 or every IPv6 address — set a `token`, or narrow `allow` to the scrapers.'
         );
      }
   }

   /**
    * Decide one scrape.
    *
    * @param string $peer The socket peer's textual IP address (never an address read from a header).
    * @param string $token The Bearer credential the request carried, `''` for none.
    * @param bool $forwarded Whether the request carries a forwarding header (`Forwarded`, `X-Forwarded-For`, `X-Real-IP`, `Via`).
    *
    * @return bool Whether the scrape is allowed.
    */
   public function authorize (string $peer, #[SensitiveParameter] string $token, bool $forwarded): bool
   {
      // ? The peer must fall inside `allow`
      if ($this->match($peer) === false) {
         return false;
      }

      // ?: No token set — a proxied request is refused (its peer is the proxy)
      if ($this->token === null) {
         return $forwarded === false;
      }

      // : Constant-time compare of the credential — of its digests, so not
      //   even its length shows in the time taken
      return hash_equals(hash('sha256', $this->token), hash('sha256', $token));
   }

   /**
    * Check a textual IP against the compiled ranges.
    */
   private function match (string $IP): bool
   {
      // ? Never match what does not parse — a NUL byte is screened first
      //   because `inet_pton()` raises a ValueError instead of returning false
      $packed = strpos($IP, "\x00") === false
         ? @inet_pton($IP)
         : false;
      if ($packed === false) {
         return false;
      }

      // ! An IPv4-mapped peer (`::ffff:203.0.113.7`) also answers to its
      //   embedded IPv4 (Peer::parse() canonicalizes the socket peer already)
      $mapped = null;
      if (
         strlen($packed) === 16
         && substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xFF\xFF"
      ) {
         $mapped = substr($packed, 12);
      }

      // @@
      foreach ($this->ranges as [$network, $mask]) {
         $bytes = strlen($network);
         if (strlen($packed) === $bytes && ($packed & $mask) === $network) {
            return true;
         }
         if ($mapped !== null && $bytes === 4 && ($mapped & $mask) === $network) {
            return true;
         }
      }

      // :
      return false;
   }

   /**
    * Check whether the ranges of one family cover its whole address space.
    *
    * @param int $bytes The family's address size: `4` (IPv4) or `16` (IPv6).
    */
   private function cover (int $bytes): bool
   {
      // ! Each range as its first and last address
      $spans = [];
      foreach ($this->ranges as [$network, $mask]) {
         if (strlen($network) === $bytes) {
            $spans[] = [$network, $network | ~$mask];
         }
      }
      // ?:
      if ($spans === []) {
         return false;
      }

      // @ Walk the spans in order: a gap before the next one means a hole
      usort($spans, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
      $first = str_repeat("\x00", $bytes);
      $last = str_repeat("\xFF", $bytes);
      // ? The space starts uncovered
      if ($spans[0][0] !== $first) {
         return false;
      }

      $reach = $spans[0][1];
      foreach ($spans as [$start, $end]) {
         // ? Already reached the last address
         if ($reach === $last) {
            return true;
         }
         // ? A hole between what is covered and the next span
         if (strcmp($start, self::increment($reach)) > 0) {
            return false;
         }
         if (strcmp($end, $reach) > 0) {
            $reach = $end;
         }
      }

      // :
      return $reach === $last;
   }

   /**
    * The packed address right after one that is not the family's last.
    */
   private static function increment (string $address): string
   {
      // @@ Add one, carrying from the last byte
      for ($i = strlen($address) - 1; $i >= 0; $i--) {
         $byte = ord($address[$i]);
         if ($byte < 255) {
            $address[$i] = chr($byte + 1);

            return $address;
         }
         $address[$i] = "\x00";
      }

      // :
      return $address;
   }

   /**
    * Compile one `allow` entry — an IP literal (implied `/32` | `/128`) or a
    * CIDR range — into a packed `[network, mask]` pair (the prefix math of
    * `TrustedProxy::parse()`, kept in sync by hand).
    *
    * @return array{string,string}
    *
    * @throws InvalidArgumentException When the entry is not a valid IP literal or CIDR range.
    */
   private static function parse (string $entry): array
   {
      // ! Whitespace-tolerant — lists loaded from files carry a trailing newline
      $entry = trim($entry);
      $address = $entry;
      $prefix = null;
      $slash = strpos($entry, '/');
      if ($slash !== false) {
         $address = substr($entry, 0, $slash);
         $prefix = substr($entry, $slash + 1);
      }

      // ? A valid IPv4/IPv6 literal (a NUL byte makes `inet_pton()` throw)
      $packed = strpos($address, "\x00") === false
         ? @inet_pton($address)
         : false;
      if ($packed === false) {
         throw new InvalidArgumentException(
            "Access: invalid `allow` entry `{$entry}` — expected an IP literal or a CIDR range."
         );
      }

      // ? Canonical digits within the family bit length (`/00` refused)
      $bits = strlen($packed) * 8;
      if ($prefix === null) {
         $length = $bits;
      }
      else if (
         ctype_digit($prefix) === true
         && ($prefix === '0' || $prefix[0] !== '0')
         && (int) $prefix <= $bits
      ) {
         $length = (int) $prefix;
      }
      else {
         throw new InvalidArgumentException(
            "Access: invalid CIDR prefix in `{$entry}` — expected /0../{$bits}."
         );
      }

      // ! An IPv4-mapped entry unwraps to its embedded IPv4 (peers arrive as
      //   the dotted quad); a prefix below /96 stays a plain IPv6 range
      if (
         strlen($packed) === 16 && $length >= 96
         && substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xFF\xFF"
      ) {
         $packed = substr($packed, 12);
         $length -= 96;
      }

      // @ The mask, and the network with its host bits zeroed
      $bytes = strlen($packed);
      $mask = str_repeat("\xFF", intdiv($length, 8));
      $remainder = $length % 8;
      if ($remainder !== 0) {
         $mask .= chr((0xFF << (8 - $remainder)) & 0xFF);
      }
      $mask = str_pad($mask, $bytes, "\x00");

      // :
      return [$packed & $mask, $mask];
   }
}
