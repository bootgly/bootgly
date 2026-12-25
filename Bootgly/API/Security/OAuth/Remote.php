<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Security\OAuth;


use const FILTER_FLAG_GLOBAL_RANGE;
use const FILTER_VALIDATE_IP;
use const PHP_INT_MAX;
use function array_slice;
use function file_get_contents;
use function filter_var;
use function hrtime;
use function http_clear_last_response_headers;
use function http_get_last_response_headers;
use function in_array;
use function inet_ntop;
use function inet_pton;
use function is_string;
use function ord;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strcasecmp;
use function stream_context_create;
use function stream_context_set_option;
use function strlen;
use function substr;
use function trim;
use Closure;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

use Bootgly\ABI\Data\URI;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\IO\Resolver;
use Bootgly\ACI\Events\Abandonment;
use Bootgly\API\Security\OAuth\Failure\Kinds;
use Bootgly\API\Security\OAuth\Remote\Request;
use Bootgly\API\Security\OAuth\Remote\Response;


/**
 * HTTP transport seam for the OAuth 2.1 client (`Bootgly\API\Security\OAuth`).
 *
 * Mirrors `Bootgly\API\Security\JWT\Remote` so `API` never imports `Bootgly\WPI`:
 * applications inject their own `Fetcher` (`fn (Request): Response`, e.g. over
 * `HTTP_Client_CLI` inside `defer()`), or rely on the hardened native fallback.
 *
 * The native fallback:
 * - resolves each hop once via `Bootgly\ABI\IO\Resolver` and dials those IP
 *   literals directly with explicit `Host` and TLS `peer_name` (preventing DNS
 *   rebinding);
 * - refuses non-public destinations (loopback, private, link-local, CGNAT,
 *   reserved, multicast, SIIT, NAT64-embedded non-public) on EVERY hop by
 *   default (`$private = false`), and still refuses public → non-public hops
 *   when `$private = true`;
 * - enforces HTTPS unless `$insecure = true` and refuses HTTPS → HTTP downgrades;
 * - NEVER follows redirects on `POST`, body-carrying requests, or requests
 *   carrying `Authorization`, `Proxy-Authorization` or `Cookie`;
 * - bounds response body size (`$size`, checked on both native and custom
 *   fetchers) and per-hop I/O time (`$timeout`).
 */
class Remote
{
   use Redactable;


   /**
    * Least remaining time (seconds) required to dial the next resolved address.
    */
   private const float TRY_FLOOR = 0.05;
   /** Strict non-IPv6 hostname / IPv4 literal grammar (no percent-encoding or sub-delims). */
   private const string HOSTNAME = '/^[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?)*\.?$/D';

   // * Config
   /**
    * Maximum response body size in bytes (checked on both native and custom fetchers).
    */
   public int $size {
      set {
         if ($value < 1) {
            throw new InvalidArgumentException('OAuth remote response size must be positive.');
         }

         $this->size = $value;
      }
   }
   /**
    * Per-hop network timeout in seconds.
    */
   public int|float $timeout {
      set {
         if ($value <= 0) {
            throw new InvalidArgumentException('OAuth remote timeout must be positive.');
         }

         $this->timeout = $value;
      }
   }
   /**
    * Maximum redirects followed on `GET` discovery requests (`POST`,
    * body-carrying requests, and requests carrying `Authorization`,
    * `Proxy-Authorization` or `Cookie` NEVER follow redirects).
    */
   public int $redirects {
      set {
         if ($value < 0) {
            throw new InvalidArgumentException('OAuth remote redirects limit must not be negative.');
         }

         $this->redirects = $value;
      }
   }
   /**
    * Allow `http://` URLs (local development/tests only; HTTPS is required by default).
    */
   public private(set) bool $insecure;
   /**
    * Allow dialing non-public IP destinations on initial hops (intranet IdPs /
    * local tests). Public → non-public redirects remain refused even when true.
    */
   public private(set) bool $private;

   // * Data
   /**
    * Optional injected fetcher: `fn (Request $Request): Response`.
    */
   #[Secret]
   private null|Closure $Fetcher;

   // * Metadata
   /**
    * System blocking name resolver shared across hops.
    */
   private Resolver $Resolver;
   /**
    * Whether the last failed `send()` was refused by a destination, scheme,
    * redirect or size security policy (never silently bypassed by fallbacks).
    */
   public private(set) bool $refused = false;
   /**
    * Whether the last native `send()` received an answer from a globally
    * routable public IP address (used to preserve public → non-public taint
    * across chained discovery hops under `$private = true`).
    */
   public private(set) bool $public = false;


   /**
    * Create an OAuth HTTP transport.
    *
    * @param null|callable $Fetcher Optional custom fetcher (`fn (Request): Response`).
    * @param int $size Maximum response body size in bytes (default 1 MiB).
    * @param int|float $timeout Per-hop timeout in seconds (default 10 s).
    * @param int $redirects Maximum redirects for `GET` discovery requests (default 3).
    * @param bool $insecure Allow `http://` endpoints (default `false`).
    * @param bool $private Allow non-public IP addresses on initial hops (default `false`).
    *
    * @throws InvalidArgumentException When size, timeout or redirects is invalid.
    */
   public function __construct (
      #[SensitiveParameter] null|callable $Fetcher = null,
      int $size = 1_048_576,
      int|float $timeout = 10,
      int $redirects = 3,
      bool $insecure = false,
      bool $private = false
   )
   {
      // * Config
      $this->size = $size;
      $this->timeout = $timeout;
      $this->redirects = $redirects;
      $this->insecure = $insecure;
      $this->private = $private;

      // * Data
      $this->Fetcher = $Fetcher === null ? null : Closure::fromCallable($Fetcher);

      // * Metadata
      $this->Resolver = new Resolver;
   }

   /**
    * Execute one OAuth HTTP request through the injected fetcher or hardened native fallback.
    *
    * Validates URI scheme/userinfo/fragment policy BEFORE dispatching to either
    * an injected `Fetcher` or the native transport.
    *
    * @param Request $Request Outbound request snapshot.
    * @param bool $publicOnly Require globally routable public IPs on every hop even when `$private === true`.
    *
    * @throws Failure `Network` on transport, policy, redirect or response-size failure.
    */
   public function send (Request $Request, bool $publicOnly = false): Response
   {
      // ! Reset per-request policy metadata
      $this->refused = false;
      $this->public = false;

      // ? Enforce scheme, userinfo and fragment policy BEFORE either Fetcher or native pull runs
      if (str_contains($Request->URI, '#')) {
         $this->refused = true;

         throw new Failure(Kinds::Network, 'OAuth remote URI must not contain a fragment.');
      }
      $Parsed = URI::parse($Request->URI);
      if ($Parsed === null) {
         $this->refused = true;

         throw new Failure(Kinds::Network, 'OAuth remote URI is not a valid absolute URI.');
      }
      if ($Parsed->userinfo !== null) {
         $this->refused = true;

         throw new Failure(Kinds::Network, 'OAuth remote URI must not carry userinfo.');
      }
      if (str_starts_with($Parsed->host, '[') === false && preg_match(self::HOSTNAME, $Parsed->host) !== 1) {
         $this->refused = true;

         throw new Failure(Kinds::Network, 'OAuth remote URI host is invalid.');
      }
      if ($Parsed->scheme !== 'https' && ($this->insecure === false || $Parsed->scheme !== 'http')) {
         $this->refused = true;

         throw new Failure(Kinds::Network, 'OAuth remote requests require HTTPS.');
      }

      // @ Injected fetcher path
      if ($this->Fetcher !== null) {
         try {
            $Response = ($this->Fetcher)($Request);
         }
         catch (Abandonment $Abandonment) {
            throw $Abandonment;
         }
         catch (Failure $Failure) {
            throw $Failure;
         }
         catch (Throwable $Throwable) {
            throw new Failure(
               Kinds::Network,
               "OAuth fetcher failed: {$Throwable->getMessage()}",
               Previous: $Throwable
            );
         }

         if ($Response instanceof Response === false) {
            throw new Failure(Kinds::Network, 'OAuth fetcher must return an OAuth\\Remote\\Response instance.');
         }
         if ($this->size < PHP_INT_MAX && strlen($Response->body) > $this->size) {
            $this->refused = true;

            throw new Failure(Kinds::Network, 'OAuth remote response exceeded the size limit.', $Response->status);
         }

         return $Response;
      }

      // @ Hardened native fallback
      return $this->pull($Request, $publicOnly);
   }

   /**
    * Assess whether `$URI`'s host should be treated as a public origin when
    * enforcing public → non-public SSRF boundaries under `$private = true`.
    *
    * Returns `false` when a custom `Fetcher` is installed (the caller owns
    * network policy) or when EVERY resolved address of `$URI` is non-public.
    * Returns `true` (fail closed) when `$URI` is invalid, fails to resolve, or
    * resolves to any globally routable public IP address.
    */
   public function check (#[SensitiveParameter] string $URI): bool
   {
      // ?: Custom Fetcher owns transport/network destination policy
      if ($this->Fetcher !== null) {
         return false;
      }

      if ($URI === '' || str_contains($URI, '#')) {
         return true;
      }
      $Parsed = URI::parse($URI);
      if (
         $Parsed === null
         || ($Parsed->scheme !== 'https' && $Parsed->scheme !== 'http')
         || $Parsed->userinfo !== null
         || (str_starts_with($Parsed->host, '[') === false && preg_match(self::HOSTNAME, $Parsed->host) !== 1)
      ) {
         return true;
      }

      $host = $Parsed->host[0] === '[' ? $Parsed->hostname : $Parsed->host;
      $addresses = $this->discover($host);
      // ? Fail closed when the origin cannot be proven private
      if ($addresses === []) {
         return true;
      }
      foreach ($addresses as $address) {
         if ($this->permit($address)) {
            return true;
         }
      }

      // :
      return false;
   }

   /**
    * Hardened native HTTP(S) fallback when no fetcher is injected.
    *
    * @throws Failure `Network` on policy refusal, network error, or size/redirect overflow.
    */
   private function pull (Request $Request, bool $publicOnly): Response
   {
      // !
      $limit = $this->size < PHP_INT_MAX ? $this->size + 1 : PHP_INT_MAX;
      if ($limit < 1) {
         $limit = 1;
      }
      $URI = $Request->URI;
      $redirected = 0;
      $public = $publicOnly;
      $canFollow = $Request->follow
         && $Request->method === 'GET'
         && $Request->body === null
         && self::carry($Request->headers) === false;

      // @@
      while (true) {
         // ? Reject fragments and parse strictly
         if (str_contains($URI, '#')) {
            $this->refused = true;

            throw new Failure(Kinds::Network, 'OAuth remote URI must not contain a fragment.');
         }
         $Hop = URI::parse($URI);
         if ($Hop === null) {
            $this->refused = true;

            throw new Failure(Kinds::Network, 'OAuth remote URI is not a valid absolute URI.');
         }
         if ($Hop->userinfo !== null) {
            $this->refused = true;

            throw new Failure(Kinds::Network, 'OAuth remote URI must not carry userinfo.');
         }
         if (str_starts_with($Hop->host, '[') === false && preg_match(self::HOSTNAME, $Hop->host) !== 1) {
            $this->refused = true;

            throw new Failure(Kinds::Network, 'OAuth remote URI host is invalid.');
         }

         $scheme = $Hop->scheme;
         if ($scheme !== 'https' && ($this->insecure === false || $scheme !== 'http')) {
            $this->refused = true;

            throw new Failure(Kinds::Network, 'OAuth remote requests require HTTPS.');
         }

         // ! Resolve once per hop — dial the literal directly to defeat DNS rebinding
         $addresses = $this->discover($Hop->host[0] === '[' ? $Hop->hostname : $Hop->host);
         if ($addresses === []) {
            throw new Failure(Kinds::Network, 'OAuth remote host could not be resolved.');
         }

         // ? Enforce destination policy: refuse non-public IPs when `$private === false`
         //   OR on any hop after a public origin already answered, and refuse mixed
         //   public + non-public DNS sets under `$private === true` (defeats dual-stack failover SSRF)
         if ($this->private === false || $public) {
            foreach ($addresses as $address) {
               if ($this->permit($address) === false) {
                  $this->refused = true;
                  $reason = $public
                     ? 'OAuth remote redirect from a public address to a non-public address was refused.'
                     : 'OAuth remote request to a non-public address was refused.';

                  throw new Failure(Kinds::Network, $reason);
               }
            }
         }
         else {
            $hasPublic = false;
            $hasNonPublic = false;
            foreach ($addresses as $address) {
               if ($this->permit($address)) {
                  $hasPublic = true;
               }
               else {
                  $hasNonPublic = true;
               }
               if ($hasPublic && $hasNonPublic) {
                  $this->refused = true;

                  throw new Failure(Kinds::Network, 'OAuth remote host resolved to mixed public and non-public addresses.');
               }
            }
         }

         // ! Build hop context with explicit `Host` and TLS `peer_name`
         $port = $Hop->port ?? ($scheme === 'https' ? 443 : 80);
         $default = $scheme === 'https' ? 443 : 80;
         $host = $Hop->port === null || $Hop->port === $default
            ? $Hop->host
            : "{$Hop->host}:{$Hop->port}";
         $path = $Hop->path === '' ? '/' : $Hop->path;
         $query = $Hop->query === null ? '' : "?{$Hop->query}";

         $headerBlock = $this->format($host, $Request->headers, $Request->body);
         $options = [
            'http' => [
               'method' => $Request->method,
               'header' => $headerBlock,
               'timeout' => $this->timeout,
               'ignore_errors' => true,
               'follow_location' => 0,
               'max_redirects' => 0,
               'protocol_version' => 1.1,
            ],
            'ssl' => [
               'verify_peer' => true,
               'verify_peer_name' => true,
               'peer_name' => $Hop->hostname,
            ],
         ];
         if ($Request->body !== null) {
            $options['http']['content'] = $Request->body;
         }
         $Context = stream_context_create($options);

         $deadline = hrtime(true) + (int) ($this->timeout * 1_000_000_000);
         $body = false;
         $answered = null;

         // @@ Dial resolved literals in resolver order until one answers
         foreach ($addresses as $index => $address) {
            if ($index > 0) {
               $remaining = ($deadline - hrtime(true)) / 1_000_000_000;
               if ($remaining < self::TRY_FLOOR) {
                  break;
               }
               stream_context_set_option($Context, 'http', 'timeout', $remaining);
            }

            $literal = str_contains($address, ':') ? "[{$address}]" : $address;
            http_clear_last_response_headers();
            $body = @file_get_contents(
               "{$scheme}://{$literal}:{$port}{$path}{$query}",
               false,
               $Context,
               0,
               $limit
            );
            if (is_string($body) || http_get_last_response_headers() !== null) {
               $answered = $address;
               break;
            }
         }

         if (is_string($body) === false) {
            throw new Failure(Kinds::Network, 'OAuth remote HTTP request failed.');
         }
         if ($this->size < PHP_INT_MAX && strlen($body) > $this->size) {
            $this->refused = true;

            throw new Failure(Kinds::Network, 'OAuth remote response exceeded the size limit.');
         }

         // ! A hop answered from a public address arms the public-origin boundary
         if ($public === false && $this->permit($answered)) {
            $public = true;
         }
         if ($public) {
            $this->public = true;
         }

         // @ Extract the final response status block (handles 1xx informational blocks)
         $headers = http_get_last_response_headers() ?? [];
         $status = 0;
         $offset = null;
         foreach ($headers as $index => $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})(?:\s|$)/', $header, $matches) !== 1) {
               continue;
            }

            $status = (int) $matches[1];
            $offset = $index;
         }
         if ($status < 100 || $status > 599 || $offset === null) {
            throw new Failure(Kinds::Network, 'OAuth remote server returned an invalid HTTP status line.');
         }

         $headers = array_slice($headers, $offset);

         // ?: Non-redirect status or redirects disallowed (`POST`, `Authorization`, `follow: false`)
         if (in_array($status, [301, 302, 303, 307, 308], true) === false || $canFollow === false) {
            return new Response($status, $body, $headers);
         }

         $location = $this->locate($headers);
         if ($location === null) {
            return new Response($status, $body, $headers);
         }
         if ($redirected >= $this->redirects) {
            $this->refused = true;

            throw new Failure(Kinds::Network, 'OAuth remote redirect limit exceeded.', $status);
         }

         // ! RFC 3986 §5 resolution against the answering hop
         $Target = $Hop->resolve($location);
         if ($Target === null) {
            $this->refused = true;

            throw new Failure(Kinds::Network, 'OAuth remote redirect target is not a valid absolute URI.', $status);
         }
         if ($Target->userinfo !== null) {
            $this->refused = true;

            throw new Failure(Kinds::Network, 'OAuth remote redirect target must not carry userinfo.', $status);
         }
         // ? Refuse HTTPS → HTTP downgrade even when `$insecure === true`
         if ($scheme === 'https' && $Target->scheme !== 'https') {
            $this->refused = true;

            throw new Failure(Kinds::Network, 'OAuth remote redirect HTTPS downgrade was refused.', $status);
         }

         $URI = (string) $Target;
         $redirected++;
      }
   }

   /**
    * Resolve one host to its canonical IP addresses once per hop.
    *
    * Overridable by a subclass in tests to model deterministic DNS answers.
    *
    * @param string $host Registered name or bare IP literal (without brackets).
    *
    * @return array<int,string> Canonical IP literals in resolver order.
    */
   protected function discover (string $host): array
   {
      // :
      return $this->Resolver->resolve($host) ?? [];
   }

   /**
    * Whether one canonical IP address is globally routable unicast (public).
    *
    * Matches `Bootgly\API\Security\JWT\Remote::permit()` — refusing loopback,
    * private, link-local, CGNAT, `0/8`, multicast, `240/4`, 6to4 relay anycast,
    * `::/96`, SIIT `::ffff:0:0/96`, NAT64 local-use `64:ff9b:1::/48`, site-local
    * `fec0::/10`, documentation `3fff::/20`, SRv6 `5f00::/16`, and any IPv4
    * embedded in the NAT64 well-known prefix `64:ff9b::/96` that is non-public.
    *
    * Overridable by a subclass in tests to model public origins on loopback.
    *
    * @param string $IP Canonical IPv4 or IPv6 literal.
    */
   protected function permit (string $IP): bool
   {
      $address = Resolver::normalize($IP);
      $packed = $address === null ? false : @inet_pton($address);
      if ($address === null || $packed === false) {
         return false;
      }

      $first = ord($packed[0]);
      if (strlen($packed) === 4) {
         // ? `0/8`, multicast `224/4`, reserved `240/4`, 6to4 relay anycast `192.88.99/24`
         if ($first === 0 || $first >= 224 || substr($packed, 0, 3) === "\xc0\x58\x63") {
            return false;
         }
      }
      else {
         // ?: NAT64 well-known prefix `64:ff9b::/96` — judge the embedded IPv4 address
         if (substr($packed, 0, 12) === "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00") {
            $embedded = inet_ntop(substr($packed, 12));

            return is_string($embedded) && $this->permit($embedded);
         }

         $second = ord($packed[1]);
         // ? `::/96`, SIIT `::ffff:0:0/96`, multicast `ff00::/8`, NAT64 local-use,
         //   site-local `fec0::/10`, documentation `3fff::/20`, SRv6 `5f00::/16`
         if (
            substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00"
            || substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff\x00\x00"
            || $first === 255
            || substr($packed, 0, 6) === "\x00\x64\xff\x9b\x00\x01"
            || ($first === 0xfe && ($second & 0xc0) === 0xc0)
            || ($first === 0x3f && $second === 0xff && (ord($packed[2]) & 0xf0) === 0)
            || ($first === 0x5f && $second === 0x00)
         ) {
            return false;
         }
      }

      // @phpstan-ignore notIdentical.alwaysTrue (GLOBAL_RANGE is narrower than valid-IP)
      return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
   }

   /**
    * Format the outgoing HTTP header block for PHP's stream wrapper.
    *
    * @param array<string,string> $headers
    */
   private function format (string $host, #[SensitiveParameter] array $headers, #[SensitiveParameter] null|string $body): string
   {
      // !
      $block = "Host: {$host}\r\n";
      $hasConnection = false;
      $hasLength = false;

      // @@
      foreach ($headers as $name => $value) {
         if (strcasecmp($name, 'Host') === 0) {
            continue;
         }
         if (strcasecmp($name, 'Connection') === 0) {
            $hasConnection = true;
         }
         if (strcasecmp($name, 'Content-Length') === 0) {
            $hasLength = true;
         }

         $block .= "{$name}: {$value}\r\n";
      }

      if ($body !== null && $hasLength === false) {
         $length = strlen($body);
         $block .= "Content-Length: {$length}\r\n";
      }
      if ($hasConnection === false) {
         $block .= "Connection: close\r\n";
      }

      // :
      return $block;
   }

   /**
    * Locate a `Location` redirect target in a raw response header block.
    *
    * @param array<int|string,string> $headers
    */
   private function locate (#[SensitiveParameter] array $headers): null|string
   {
      foreach ($headers as $header) {
         if (preg_match('/^Location\s*:\s*(.*)$/i', $header, $matches) !== 1) {
            continue;
         }

         return trim($matches[1]);
      }

      return null;
   }

   /**
    * Check whether outgoing headers carry a sensitive credential header.
    *
    * @param array<string,string> $headers
    */
   private static function carry (#[SensitiveParameter] array $headers): bool
   {
      foreach ($headers as $name => $value) {
         foreach (Request::SENSITIVE_HEADERS as $sensitive) {
            if (strcasecmp($name, $sensitive) === 0) {
               return true;
            }
         }
      }

      return false;
   }
}
