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


use const FILTER_VALIDATE_EMAIL;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;
use function array_key_exists;
use function array_unique;
use function array_values;
use function bin2hex;
use function chmod;
use function clearstatcache;
use function explode;
use function fclose;
use function fflush;
use function file_get_contents;
use function filter_var;
use function flock;
use function fopen;
use function fstat;
use function fsync;
use function function_exists;
use function fwrite;
use function hash;
use function hash_equals;
use function inet_pton;
use function intdiv;
use function is_array;
use function is_dir;
use function is_file;
use function is_int;
use function is_link;
use function is_string;
use function json_decode;
use function json_encode;
use function lstat;
use function max;
use function min;
use function mkdir;
use function parse_url;
use function posix_geteuid;
use function preg_match;
use function random_bytes;
use function rename;
use function rtrim;
use function sort;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function substr_count;
use function time;
use function trim;
use function umask;
use function unlink;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

use Bootgly\ABI\Context;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Account;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Certificates;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\CertificateSnapshot;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Exceptions\ServerException;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Swaps;


/**
 * Auto-TLS configuration — the typed form of the HTTP Server TLS config.
 *
 * Passing an AutoTLS instance as `HTTP_Server_CLI\Configs(AutoTLS:)` makes
 * the server manage its own certificate: it boots on a temporary self-signed
 * certificate, obtains a real one from an ACME CA (Let's Encrypt by default)
 * in the background, hot-swaps it into the live listening sockets and renews
 * it automatically before expiry.
 *
 * Trust boundary: the configured runtime UID is trusted. The implementation
 * rejects link substitution, validates exact bytes and isolates active worker
 * credentials from later store replacement, but code already executing as the
 * same UID can also alter process memory or its private artifacts. Isolate
 * mutually untrusted applications under different UIDs/containers.
 *
 * Misconfiguration fails here, at construction — never later at the CA.
 */
class AutoTLS
{
   public const string DIRECTORY = 'https://acme-v02.api.letsencrypt.org/directory';
   public const string STAGING = 'https://acme-staging-v02.api.letsencrypt.org/directory';

   public const int DEFAULT_THRESHOLD = 30;
   public const int DEFAULT_BITS = 2048;
   public const int DEFAULT_PORT = 80;

   // * Config
   /**
    * Certificate SAN domain set; `domains[0]` is the Common Name and names
    * the certificate storage directory. Wildcards are rejected — HTTP-01
    * cannot validate them (DNS-01 is deferred).
    * @var array<int,string>
    */
   public private(set) array $domains;
   /**
    * ACME account contact email.
    */
   public private(set) string $email;
   /**
    * Whether the Let's Encrypt staging environment is used — staged
    * certificates are stored apart and never satisfy production checks.
    */
   public private(set) bool $staging;
   /**
    * ACME directory URL. An explicit value wins over `$staging`.
    */
   public private(set) string $directory;
   /**
    * Storage base path (default: `Context::locate('security/tls/')`).
    */
   public private(set) string $path;
   /**
    * HTTP-01 token spool. Instances sharing one validation port must point at
    * the same directory; an explicit path enables safe cross-instance sharing.
    */
   public private(set) string $challenges;
   /**
    * Renewal threshold in days (1–89). Defaults to `self::DEFAULT_THRESHOLD`
    * (30) when omitted; when omitted (`threshold: null`), renewal uses 1/3 of
    * the installed certificate's lifetime instead of a fixed day count.
    */
   public private(set) int $threshold;
   /**
    * RSA key size for the account and certificate keys (>= 2048).
    */
   public private(set) int $bits;
   /**
    * RFC 8555 §7.3 `termsOfServiceAgreed`. Auto-TLS follows the
    * Caddy/Traefik model: configuring issuance IS the agreement, so this
    * defaults to true; passing `false` refuses construction — the CA
    * makes issuance impossible without it.
    */
   public private(set) bool $agreement;
   /**
    * HTTP-01 validation port the CA connects to (80 for real CAs;
    * configurable for test CAs — Pebble validates on 5002).
    */
   public private(set) int $port;
   /**
    * TLS peer verification when talking to the ACME directory
    * (false only for test CAs with a private root, e.g. Pebble).
    */
   public private(set) bool $verify;
   /**
    * Extra HTTPS origins explicitly trusted for CA-delegated ACME endpoints.
    * The directory origin is always included by the protocol client.
    * @var array<int,string>
    */
   public private(set) array $authorities;
   /** Explicit private/test-CA egress opt-in; origins still pin their first IP. */
   public private(set) bool $allowPrivate;
   /**
    * Extra SSL stream-context options merged into the server `$context`.
    * @var array<string,mixed>
    */
   public private(set) array $options;
   /**
    * Public HTTPS port advertised in port-80 `308` redirects when deployed
    * behind port mapping, NAT or a TCP pass-through proxy (`null` uses the
    * Auto-TLS listener's bound port; `443` is omitted from the Location URL).
    */
   public private(set) null|int $publicPort;

   // * Metadata
   /**
    * Whether an explicit `threshold` (in days) was passed at construction.
    * When false, `schedule()` renews proportionally at 1/3 of certificate
    * lifetime; when true, `threshold` applies unless it is >= the lifetime.
    */
   private bool $customThreshold;
   /**
    * Configuration identity — SHA-256 over the canonical (sorted) SAN set
    * plus the ACME directory URL. Persisted in the certificate manifest and
    * embedded in the store directory name: changing a SAN or switching CAs
    * can never silently reuse a certificate issued for another identity.
    */
   public private(set) string $identity;
   /**
    * Per-INSTANCE swap-rendezvous identity — random at construction and
    * fork-inherited. Its filesystem namespace is created lazily by the demoted
    * publisher; workers forked before publication independently join the same
    * lease. Unrelated servers on one storage base therefore cannot clobber each
    * other's desired/applied attempts. Identity scoping is not enough: two
    * masters may legitimately serve the same SAN set.
    */
   public private(set) string $instance;
   /**
    * The ACME account — one per Certificate Authority SERVICE (the full
    * directory URL, not only its host): two ACME services under different
    * paths of the same authority never share a key or `kid`.
    */
   public private(set) Account $Account {
      get {
         if (isSet($this->Account) === false) {
            // ! Truncated readable host + directory-URL digest — the
            //   component stays far below NAME_MAX for any valid hostname
            $host = parse_url($this->directory)['host'] ?? 'unknown';
            $service = substr(hash('sha256', $this->directory), 0, 32);
            $authority = substr($host, 0, 40) . "-{$service}";

            $this->Account = new Account("{$this->path}account/{$authority}/", $this->bits);
         }

         return $this->Account;
      }
   }
   /**
    * The certificate store — one per configuration identity.
    */
   public private(set) Certificates $Certificates {
      get {
         if (isSet($this->Certificates) === false) {
            // ! Identity-named directory: a truncated readable label plus
            //   128 bits of the identity digest — distinct SAN sets or CAs
            //   never share a store (an 8-hex prefix admitted a practical
            //   chosen collision), and a 253-byte primary domain can never
            //   overflow the 255-byte filesystem component limit
            $suffix = substr($this->identity, 0, 32);
            $name = substr($this->domains[0], 0, 40)
               . ($this->staging ? '-staging' : '')
               . "-{$suffix}";

            $this->Certificates = new Certificates(
               "{$this->path}certificates/{$name}/",
               $this->identity
            );
         }

         return $this->Certificates;
      }
   }
   /** Backing store for `$Swaps` — replaceable, so `retire()` can drop it. */
   private null|Swaps $Rendezvous = null;
   /**
    * Generation-aware swap rendezvous shared by THIS server's master and
    * workers through a fork-inherited identity and an inherited or joined
    * lease — never by another server on the same storage base.
    */
   public Swaps $Swaps {
      get => $this->Rendezvous ??= new Swaps("{$this->path}swaps/", $this->instance);
   }
   /**
    * SSL stream-context options for the server socket: the installed ACME
    * certificate when committed, else the self-signed bootstrap. Never
    * cached — the manifest changes under a live server (hot swap).
    * @var array<string,mixed>
    */
   public array $context {
      get {
         $context = [];

         $Snapshot = $this->snapshot();
         if ($Snapshot !== null) {
            $context = $Snapshot->secure();
         }

         // : User options merge in, but the managed credential keys are
         //   reserved (rejected at construction)
         return $this->options + $context;
      }
   }
   /**
    * Persisted issuance backoff schedule (`attempts`, `retry` timestamp and
    * last `error` message from `order.json`).
    * @var array{attempts:int, retry:int, error:string}
    */
   public array $backoff {
      get => $this->recall();
   }


   /**
    * @param array<int,mixed> $domains List of domain name strings — every
    *                                  entry is validated at construction.
    * @param array<string,mixed> $options
    * @param array<int,mixed> $authorities Runtime validation rejects non-strings.
    *
    * @throws InvalidArgumentException On any invalid configuration value.
    */
   public function __construct (
      array $domains,
      string $email,
      bool $staging = false,
      null|string $directory = null,
      null|string $path = null,
      null|string $challenges = null,
      null|int $threshold = null,
      int $bits = self::DEFAULT_BITS,
      bool $agreement = true,
      int $port = self::DEFAULT_PORT,
      bool $verify = true,
      array $options = [],
      array $authorities = [],
      bool $allowPrivate = false,
      null|int $publicPort = null
   )
   {
      // ? Validate the domain set — HTTP-01 constraints apply
      if ($domains === []) {
         throw new InvalidArgumentException(
            'Invalid AutoTLS `domains`: at least one domain is required.'
         );
      }
      $names = [];
      foreach ($domains as $domain) {
         if (is_string($domain) === false || $domain === '') {
            throw new InvalidArgumentException(
               'Invalid AutoTLS `domains`: every entry must be a non-empty string.'
            );
         }

         $name = strtolower($domain);

         if (str_contains($name, '*')) {
            throw new InvalidArgumentException(
               "Invalid AutoTLS domain `{$domain}`: wildcards require the DNS-01 challenge, which is not supported (HTTP-01 only)."
            );
         }
         if (
            preg_match(
               '/^(?=.{1,253}$)([a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?\.)*[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?$/',
               $name
            ) !== 1
         ) {
            throw new InvalidArgumentException(
               "Invalid AutoTLS domain `{$domain}`: expected a valid hostname."
            );
         }

         $names[] = $name;
      }
      // ! Canonicalize: duplicates collapse (order preserved — `domains[0]`
      //   stays the primary name)
      $names = array_values(array_unique($names));

      // ? Validate the operational values — fail at construction, not at the CA
      if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
         throw new InvalidArgumentException(
            "Invalid AutoTLS `email` `{$email}`: expected a valid contact address."
         );
      }
      if ($agreement === false) {
         throw new InvalidArgumentException(
            'Invalid AutoTLS `agreement`: the CA Terms of Service must be agreed to (RFC 8555 §7.3) — configuring Auto-TLS implies agreement (the Caddy model); pass `true` or drop the argument.'
         );
      }
      if ($threshold !== null && ($threshold < 1 || $threshold > 89)) {
         throw new InvalidArgumentException(
            "Invalid AutoTLS `threshold` `{$threshold}`: expected 1-89 days."
         );
      }
      if ($bits < 2048) {
         throw new InvalidArgumentException(
            "Invalid AutoTLS `bits` `{$bits}`: RSA keys must be at least 2048 bits."
         );
      }
      if ($port < 1 || $port > 65535) {
         throw new InvalidArgumentException(
            "Invalid AutoTLS `port` `{$port}`: expected 1-65535."
         );
      }
      if ($publicPort !== null && ($publicPort < 1 || $publicPort > 65535)) {
         throw new InvalidArgumentException(
            "Invalid AutoTLS `publicPort` `{$publicPort}`: expected 1-65535."
         );
      }
      if ($directory !== null && self::validate($directory) === false) {
         throw new InvalidArgumentException(
            "Invalid AutoTLS `directory` `{$directory}`: expected an unambiguous https:// URL with a valid host and port."
         );
      }
      $origins = [];
      foreach ($authorities as $authority) {
         if (is_string($authority) === false || self::validate($authority, true) === false) {
            $given = is_string($authority) ? $authority : '(non-string)';
            throw new InvalidArgumentException(
               "Invalid AutoTLS delegated authority `{$given}`: expected an https:// origin without path, query, credentials or fragment."
            );
         }
         $origins[] = $authority;
      }

      // ? Validate the storage path — the privileged boot writes into and
      //   hands off this tree; it must be a dedicated absolute directory,
      //   never `/`, a relative path or a traversal-equivalent one
      $base = rtrim($path ?? Context::locate('security/tls/'), '/');
      if (
         $base === ''
         || str_starts_with($base, '/') === false
         || substr_count($base, '/') < 2
         || preg_match('/[\x00-\x1f\x7f]/', $base) === 1
         || str_contains("/{$base}/", '/../')
         || str_contains("/{$base}/", '/./')
      ) {
         $given = $path ?? '(default)';
         throw new InvalidArgumentException(
            "Invalid AutoTLS `path` `{$given}`: expected a dedicated absolute directory at least two levels deep, without `.`/`..` segments."
         );
      }

      $challengeBase = rtrim($challenges ?? "{$base}/challenges", '/');
      if (
         $challengeBase === ''
         || str_starts_with($challengeBase, '/') === false
         || substr_count($challengeBase, '/') < 2
         || preg_match('/[\x00-\x1f\x7f]/', $challengeBase) === 1
         || str_contains("/{$challengeBase}/", '/../')
         || str_contains("/{$challengeBase}/", '/./')
      ) {
         $given = $challenges ?? '(storage path + /challenges)';
         throw new InvalidArgumentException(
            "Invalid AutoTLS `challenges` `{$given}`: expected a dedicated absolute directory at least two levels deep, without `.`/`..` segments."
         );
      }

      // ? Reserve the managed credential keys — a partial override could
      //   pair an unrelated certificate with the managed private key, and a
      //   null-valued key would suppress the managed credential entirely
      //   (`array_key_exists`, never `isset`: null must also be rejected).
      //   `SNI_server_certs` is a second credential SELECTOR: PHP serves its
      //   pathname-based entries to matching SNI clients INSTEAD of the
      //   sealed managed leaf, bypassing every validation/ACK — reserved too.
      foreach (['SNI_server_certs', 'local_cert', 'local_pk', 'passphrase'] as $managed) {
         if (array_key_exists($managed, $options)) {
            throw new InvalidArgumentException(
               "Invalid AutoTLS `options`: `{$managed}` is managed by Auto-TLS and cannot be overridden."
            );
         }
      }

      // * Config
      $this->domains = $names;
      $this->email = $email;
      $this->staging = $staging;
      $this->directory = $directory ?? ($staging ? self::STAGING : self::DIRECTORY);
      $this->path = "{$base}/";
      $this->challenges = "{$challengeBase}/";
      $this->threshold = $threshold ?? self::DEFAULT_THRESHOLD;
      $this->bits = $bits;
      $this->agreement = $agreement;
      $this->port = $port;
      $this->verify = $verify;
      $this->options = $options;
      $this->authorities = $origins;
      $this->allowPrivate = $allowPrivate;
      $this->publicPort = $publicPort;

      // * Metadata
      $this->customThreshold = $threshold !== null;
      $sorted = $names;
      sort($sorted);
      $this->identity = hash('sha256', json_encode([$sorted, $this->directory], JSON_THROW_ON_ERROR));
      $this->instance = bin2hex(random_bytes(8));
   }

   /** Validate one unambiguous HTTPS URL or origin without performing I/O. */
   private static function validate (string $URL, bool $origin = false): bool
   {
      if (
         $URL === '' || strlen($URL) > 8192
         || preg_match('/[\x00-\x20\x7f]/', $URL) === 1
         || str_contains($URL, '\\')
      ) {
         return false;
      }

      try {
         $parts = parse_url($URL);
      }
      catch (Throwable) {
         return false;
      }
      if (
         is_array($parts) === false
         || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
         || is_string($parts['host'] ?? null) === false
         || $parts['host'] === ''
         || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
      ) {
         return false;
      }

      $host = $parts['host'];
      if (str_starts_with($host, '[')) {
         if (
            str_ends_with($host, ']') === false
            || str_contains(substr($host, 1, -1), ':') === false
            || @inet_pton(substr($host, 1, -1)) === false
         ) {
            return false;
         }
      }
      else {
         if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
         }
         if (
            $host === ''
            || (
               @inet_pton($host) === false
               && preg_match(
                  '/^(?=.{1,253}$)([a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?\.)*[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?$/i',
                  $host
               ) !== 1
            )
         ) {
            return false;
         }
      }

      /** @var mixed $port parse_url() accepts zero despite its static stub. */
      $port = $parts['port'] ?? 443;
      if (is_int($port) === false || $port < 1 || $port > 65535) {
         return false;
      }
      if ($origin) {
         $path = $parts['path'] ?? '';

         return ($path === '' || $path === '/') && isset($parts['query']) === false;
      }

      return true;
   }

   /**
    * Give up this configuration's swap rendezvous: close the lease descriptor
    * and drop the retired object.
    *
    * `Swaps::release()` is deliberately terminal for the object it is called
    * on, so a stale reference can never resurrect a namespace the system has
    * already decided is collectable. The OWNER is a different matter: a
    * startup abort that gets retried, `secure: null` followed by re-enabling,
    * and a rejected candidate all hand this object back, and it has to be able
    * to publish again. Minting the replacement costs nothing — the `Swaps`
    * constructor performs no filesystem I/O, so the namespace is created only
    * once a publisher actually enters it.
    *
    * Auxiliary children and the pre-`pcntl_exec` handoff deliberately do NOT
    * use this: they are dropping an inherited copy they never owned, and a
    * replacement there could claim a namespace nothing supervises.
    */
   public function retire (): void
   {
      $this->Rendezvous?->release();
      $this->Rendezvous = null;
   }

   /**
    * Whether an installed (non-bootstrap) certificate exists, has not
    * expired AND covers this configuration's domain set — a matching pair
    * issued for other names (a swapped store) is never treated as healthy.
    */
   public function check (): bool
   {
      return $this->snapshot(allowBootstrap: false) !== null;
   }

   /**
    * Return one generation only after fullchain, hashes, pair, dates and SANs
    * were validated over the same manifest selection.
    */
   public function snapshot (
      null|string $generation = null,
      bool $allowBootstrap = true
   ): null|CertificateSnapshot
   {
      if (Context::prepare($this->path, create: false) === false) {
         return null;
      }

      return $this->Certificates->snapshot(
         $this->domains,
         $generation,
         $allowBootstrap
      );
   }

   /**
    * Compute the renewal schedule for an installed (non-bootstrap) certificate
    * snapshot — or the current installed one when omitted — in seconds.
    *
    * When `threshold` was omitted (`null`), renewal becomes due when remaining
    * lifetime is `<= floor($lifetime / 3)` (30 d on 90 d, 21.3 d on 64 d,
    * 15 d on 45 d, 2 d on 6 d, 8 h on 1 d). When an explicit `threshold` was
    * supplied, it applies while strictly below the certificate's lifetime; if
    * `threshold * 86400 >= $lifetime`, the window is clamped to
    * `floor($lifetime / 3)` (minimum 60 s when `$lifetime > 60`) and
    * `clamped` is returned as `true` so renewal never loops.
    *
    * Returns `null` when no valid non-bootstrap certificate is installed.
    *
    * @return null|array{due:int, window:int, lifetime:int, clamped:bool}
    */
   public function schedule (null|CertificateSnapshot $Snapshot = null): null|array
   {
      $Snapshot ??= $this->snapshot(allowBootstrap: false);
      if ($Snapshot === null || $Snapshot->bootstrap) {
         return null;
      }

      $lifetime = $Snapshot->expires - $Snapshot->validFrom;
      if ($lifetime <= 0) {
         return [
            'due' => $Snapshot->expires,
            'window' => 0,
            'lifetime' => 0,
            'clamped' => false
         ];
      }

      $proportional = $lifetime > 60
         ? min($lifetime - 1, max(60, intdiv($lifetime, 3)))
         : intdiv($lifetime, 3);
      $clamped = false;
      if ($this->customThreshold) {
         $requested = $this->threshold * 86400;
         if ($requested < $lifetime) {
            $window = $requested;
         }
         else {
            $window = $proportional;
            $clamped = true;
         }
      }
      else {
         $window = $proportional;
      }

      // :
      return [
         'due' => $Snapshot->expires - $window,
         'window' => $window,
         'lifetime' => $lifetime,
         'clamped' => $clamped
      ];
   }

   /**
    * Ensure a servable certificate exists: reuse the current one (installed
    * or bootstrap) while unexpired, else generate the self-signed bootstrap.
    * Reuse is revalidated on disk — an installed pair must still match and
    * a bootstrap must carry exactly this configuration's SAN set.
    */
   public function forge (): void
   {
      if (Context::prepare($this->path, create: false) === false) {
         $reason = Context::$reason;
         throw new RuntimeException(
            "Auto-TLS storage directory `{$this->path}` could not be prepared safely: {$reason}"
         );
      }

      $Snapshot = $this->snapshot();
      if ($Snapshot !== null && $Snapshot->expires > time()) {
         return;
      }

      $this->Certificates->forge($this->domains, $this->bits);
   }

   /**
    * Threshold-, lock- and backoff-guarded issuance: register the account
    * when needed, order, validate and install. Returns true when a new
    * certificate was installed; false when nothing was due, another process
    * holds the renewal lock or a previous failure is still backing off.
    * Every failure after the lock is recorded for backoff and rethrown.
    *
    * @throws Throwable Typed ACME exceptions (`Exceptioning`) from the
    *                   protocol layer, plus local crypto/storage failures
    *                   (`RuntimeException`/`InvalidArgumentException`).
    */
   public function renew (): bool
   {
      // ! Single-flight — cross-process and cross-instance flock, under
      //   the same containment policy as the certificate store
      if ($this->contain("{$this->path}renew.lock") === false) {
         throw new RuntimeException(
            "AutoTLS storage path `{$this->path}` crosses a symlink — refusing to operate through it."
         );
      }
      if (Context::prepare($this->path) === false) {
         $reason = Context::$reason;
         throw new RuntimeException(
            "AutoTLS storage directory `{$this->path}` could not be prepared safely: {$reason}"
         );
      }
      if (is_dir($this->path) === false) {
         if (@mkdir($this->path, 0700, true) === false && is_dir($this->path) === false) {
            throw new RuntimeException(
               "AutoTLS storage directory `{$this->path}` could not be created."
            );
         }
      }
      // @phpstan-ignore identical.alwaysFalse (intentional post-mkdir containment recheck)
      if ($this->contain("{$this->path}renew.lock") === false) {
         throw new RuntimeException(
            "AutoTLS storage path `{$this->path}` became unsafe while preparing the renewal lock."
         );
      }
      $Lock = $this->open("{$this->path}renew.lock");
      if ($Lock === null) {
         throw new RuntimeException(
            "AutoTLS renewal lock at `{$this->path}renew.lock` could not be opened safely."
         );
      }
      if (flock($Lock, LOCK_EX | LOCK_NB) === false) {
         fclose($Lock);

         return false;
      }

      try {
         // ? Renewal window — nothing due yet
         $schedule = $this->schedule();
         if ($schedule !== null && time() < $schedule['due']) {
            return false;
         }

         // ? Backoff — a previous failure is still cooling down
         $schedule = $this->recall();
         if (time() < $schedule['retry']) {
            return false;
         }

         // @ Order — the issuer writes to this configuration's exact spool;
         //   responders may have several paths chartered in the same process.
         $Client = new ACME_Client(
            $this->Account,
            $this->directory,
            $this->verify,
            challenges: $this->challenges,
            authorities: $this->authorities,
            allowPrivate: $this->allowPrivate
         );
         $resumed = false;
         try {
            try {
               $Client->register($this->email, $this->agreement);
               $issued = $this->resume($Client);
               if ($issued !== null) {
                  $resumed = true;
               }
               else {
                  $issued = $Client->order($this->domains, $this->bits, $this->hold(...));
               }
            }
            catch (ServerException $Exception) {
               // ?! accountDoesNotExist — the persisted kid no longer names
               //   a usable account (deactivated / replaced CA state): drop
               //   it and any pending order tied to it, then retry once
               if (str_ends_with($Exception->type, ':accountDoesNotExist') === false) {
                  throw $Exception;
               }

               $this->discard();
               $this->Account->reset();
               $Client->register($this->email, $this->agreement);
               $issued = $Client->order($this->domains, $this->bits, $this->hold(...));
               $resumed = false;
            }

            // ! Validation + install failures also enter the backoff — every
            //   failure after the lock is recorded. If a resumed certificate
            //   failed cryptographic/SAN/validity validation, drop the stale
            //   pending order so the next attempt places a fresh one (keep it
            //   on storage/disk-full persistence errors so the issued cert is
            //   not lost).
            try {
               $this->Certificates->install(
                  $issued['certificate'],
                  $issued['key'],
                  $this->domains
               );
            }
            catch (RuntimeException $InstallError) {
               $message = $InstallError->getMessage();
               if (
                  $resumed
                  && (
                     str_starts_with($message, 'ACME install rejected')
                     || str_starts_with($message, 'ACME install received')
                  )
               ) {
                  $this->discard();
               }

               throw $InstallError;
            }
         }
         catch (Throwable $Throwable) {
            // ! A problem-document `Retry-After` (e.g. rateLimited) extends
            //   the persisted backoff — the CA's schedule is authoritative
            $after = $Throwable instanceof ServerException
               ? $Throwable->retryAfter
               : null;
            $this->record($schedule['attempts'] + 1, $Throwable->getMessage(), $after);

            throw $Throwable;
         }

         // @ A success clears any pending order and resets the backoff
         $this->discard();
         if (is_file("{$this->Certificates->path}order.json")) {
            @unlink("{$this->Certificates->path}order.json");
         }

         // :
         return true;
      }
      finally {
         flock($Lock, LOCK_UN);
         fclose($Lock);
      }
   }

   /** @return resource|null Open one regular private state file. */
   private function open (string $file): mixed
   {
      if ($this->contain($file) === false || is_link($file)) {
         return null;
      }

      $before = @lstat($file);
      $previousMask = umask(0077);
      try {
         $Handle = $before === false
            ? @fopen($file, 'x+b')
            : @fopen($file, 'c+b');
         // @phpstan-ignore identical.alwaysTrue (intentional final-link race recheck)
         if ($Handle === false && $before === false && is_link($file) === false) {
            // @phpstan-ignore function.impossibleType (stat()/lstat() are never cached; PHPStan 2.3 remembers them until clearstatcache())
            $before = @lstat($file);
            $Handle = @fopen($file, 'c+b');
         }
      }
      finally {
         umask($previousMask);
      }
      if ($Handle === false) {
         return null;
      }

      $opened = fstat($Handle);
      $after = @lstat($file);
      if (is_array($opened) === false || is_array($after) === false) {
         fclose($Handle);
         return null;
      }
      $same = $opened['dev'] === $after['dev']
         && $opened['ino'] === $after['ino']
         && ((int) $opened['mode'] & 0170000) === 0100000;
      if (is_array($before)) {
         $same = $same
            && $before['dev'] === $opened['dev']
            && $before['ino'] === $opened['ino'];
      }
      if ($same === false || @chmod($file, 0600) === false) {
         fclose($Handle);
         return null;
      }
      $secured = @lstat($file);
      $opened = fstat($Handle);
      if (
         // @phpstan-ignore function.alreadyNarrowedType, identical.alwaysFalse (stat()/lstat() are never cached; PHPStan 2.3 remembers them until clearstatcache())
         is_array($secured) === false || is_array($opened) === false
         || $secured['dev'] !== $opened['dev']
         || $secured['ino'] !== $opened['ino']
         || ((int) $opened['mode'] & 0777) !== 0600
      ) {
         fclose($Handle);
         return null;
      }

      return $Handle;
   }

   /**
    * Whether a file under this configuration's storage base is link-free
    * and contained — the lock and backoff files honor the same boundary
    * as the certificate store and the account.
    */
   private function contain (string $file): bool
   {
      if (
         str_starts_with($file, $this->path) === false
         || str_contains("{$file}/", '/../')
         || str_contains("{$file}/", '/./')
      ) {
         return false;
      }

      $walk = '';
      foreach (explode('/', trim($file, '/')) as $segment) {
         if ($segment === '') {
            continue;
         }

         $walk .= "/{$segment}";
         if (is_link($walk)) {
            return false;
         }
      }

      // :
      return true;
   }

   /**
    * Persist a pending order's private key (`pending.key.pem`, 0600) and
    * metadata (`pending.json`, 0600) atomically BEFORE `finalize` is posted.
    * Throws if either write fails so `finalize` is never sent unpersisted.
    */
   private function hold (
      string $URL,
      #[SensitiveParameter] string $key,
      null|string $finalize = null
   ): void
   {
      if (self::validate($URL) === false) {
         throw new RuntimeException(
            "AutoTLS refused to persist invalid pending order URL `{$URL}`."
         );
      }
      if ($finalize !== null && self::validate($finalize) === false) {
         throw new RuntimeException(
            "AutoTLS refused to persist invalid pending finalize URL `{$finalize}`."
         );
      }

      $keyFile = "{$this->Certificates->path}pending.key.pem";
      $metaFile = "{$this->Certificates->path}pending.json";

      if ($this->persist($keyFile, $key) === false) {
         throw new RuntimeException(
            "AutoTLS pending order private key could not be persisted at `{$keyFile}` — refusing to finalize."
         );
      }

      $payload = [
         'order' => $URL,
         'identity' => $this->identity,
         'keyHash' => hash('sha256', $key),
         'created' => time()
      ];
      if ($finalize !== null) {
         $payload['finalize'] = $finalize;
      }

      $metadata = json_encode($payload, JSON_THROW_ON_ERROR);
      if ($this->persist($metaFile, $metadata) === false) {
         $this->discard();
         throw new RuntimeException(
            "AutoTLS pending order metadata could not be persisted at `{$metaFile}` — refusing to finalize."
         );
      }
   }

   /**
    * Resume a previously persisted pending order, pairing it with its exact
    * hash-verified private key from `pending.key.pem`.
    *
    * @return null|array{certificate:string, key:string}
    */
   private function resume (ACME_Client $Client): null|array
   {
      $metaFile = "{$this->Certificates->path}pending.json";
      $keyFile = "{$this->Certificates->path}pending.key.pem";
      if (
         $this->contain($metaFile) === false
         || $this->contain($keyFile) === false
         || Context::prepare($this->Certificates->path, create: false) === false
      ) {
         return null;
      }

      $hasMeta = is_link($metaFile) === false && is_file($metaFile);
      $hasKey = is_link($keyFile) === false && is_file($keyFile);
      if ($hasMeta === false && $hasKey === false) {
         return null;
      }
      if ($hasMeta === false || $hasKey === false) {
         $this->discard();

         return null;
      }

      $metaRaw = @file_get_contents($metaFile, false, null, 0, 65537);
      $key = @file_get_contents($keyFile, false, null, 0, 65537);
      $decoded = is_string($metaRaw) && strlen($metaRaw) <= 65536
         ? json_decode($metaRaw, true)
         : null;
      $URL = is_array($decoded) ? ($decoded['order'] ?? null) : null;
      $identity = is_array($decoded) ? ($decoded['identity'] ?? null) : null;
      $keyHash = is_array($decoded) ? ($decoded['keyHash'] ?? null) : null;
      $created = is_array($decoded) ? ($decoded['created'] ?? null) : null;
      $finalize = is_array($decoded) ? ($decoded['finalize'] ?? null) : null;

      if (
         is_string($key) === false || $key === '' || strlen($key) > 65536
         || is_string($URL) === false || self::validate($URL) === false
         || is_string($identity) === false || hash_equals($this->identity, $identity) === false
         || is_string($keyHash) === false || preg_match('/^[a-f0-9]{64}$/', $keyHash) !== 1
         || hash_equals($keyHash, hash('sha256', $key)) === false
         || is_int($created) === false || $created <= 0
         || ($finalize !== null && (is_string($finalize) === false || self::validate($finalize) === false))
      ) {
         $this->discard();

         return null;
      }

      $certificate = $Client->resume(
         $URL,
         created: $created,
         key: $key,
         domains: $this->domains,
         finalize: $finalize
      );
      if ($certificate === null) {
         $this->discard();

         return null;
      }

      // :
      return [
         'certificate' => $certificate,
         'key' => $key
      ];
   }

   /** Remove pending order metadata and secret key files inside the store. */
   private function discard (): void
   {
      foreach (['pending.json', 'pending.key.pem'] as $name) {
         $file = "{$this->Certificates->path}{$name}";
         if ($this->contain($file) && is_link($file) === false && is_file($file)) {
            @unlink($file);
         }
      }
   }

   /**
    * Atomically persist one private `0600` file inside the certificate store
    * (link-free, ACL-clamped before any secret byte is written, fsynced).
    */
   private function persist (string $file, #[SensitiveParameter] string $contents): bool
   {
      if ($this->contain($file) === false) {
         return false;
      }
      if (Context::prepare($this->Certificates->path) === false) {
         return false;
      }
      if (is_dir($this->Certificates->path) === false) {
         if (@mkdir($this->Certificates->path, 0700, true) === false && is_dir($this->Certificates->path) === false) {
            return false;
         }
      }
      // @phpstan-ignore identical.alwaysFalse (intentional post-mkdir containment recheck)
      if ($this->contain($file) === false) {
         return false;
      }

      $temporary = "{$file}." . bin2hex(random_bytes(8)) . '.tmp';
      $previousMask = umask(0077);
      try {
         $Handle = @fopen($temporary, 'x+b');
      }
      finally {
         umask($previousMask);
      }
      if ($Handle === false) {
         return false;
      }

      $EUID = function_exists('posix_geteuid') ? posix_geteuid() : -1;
      $opened = @fstat($Handle);
      clearstatcache(true, $temporary);
      $named = @lstat($temporary);
      $sealed = is_array($opened)
         && is_array($named)
         && ((int) $opened['mode'] & 0170000) === 0100000
         && ((int) $named['mode'] & 0170000) === 0100000
         && (int) $opened['nlink'] === 1
         && ($EUID < 0 || (int) $opened['uid'] === $EUID)
         && $opened['dev'] === $named['dev']
         && $opened['ino'] === $named['ino']
         && is_link($temporary) === false;
      if ($sealed && ((int) $opened['mode'] & 0777) !== 0600) {
         $sealed = @chmod($temporary, 0600) === true;
         if ($sealed) {
            clearstatcache(true, $temporary);
            $opened = @fstat($Handle);
            $named = @lstat($temporary);
            $sealed = is_array($opened)
               && is_array($named)
               && ((int) $opened['mode'] & 0170000) === 0100000
               && ((int) $named['mode'] & 0170000) === 0100000
               && (int) $opened['nlink'] === 1
               && ($EUID < 0 || (int) $opened['uid'] === $EUID)
               && $opened['dev'] === $named['dev']
               && $opened['ino'] === $named['ino']
               && ((int) $opened['mode'] & 0777) === 0600
               && ((int) $named['mode'] & 0777) === 0600;
         }
      }
      if ($sealed === false) {
         fclose($Handle);
         @unlink($temporary);

         return false;
      }

      $committed = false;
      try {
         $written = false;
         try {
            $length = strlen($contents);
            $offset = 0;
            while ($offset < $length) {
               $bytes = @fwrite($Handle, substr($contents, $offset));
               if ($bytes === false || $bytes === 0) {
                  break;
               }
               $offset += $bytes;
            }
            $written = $offset === $length
               && @fflush($Handle)
               && (!function_exists('fsync') || @fsync($Handle));
         }
         finally {
            fclose($Handle);
         }

         if ($written && @rename($temporary, $file)) {
            $committed = true;
         }
      }
      finally {
         if ($committed === false) {
            @unlink($temporary);
         }
      }

      return $committed;
   }

   /**
    * Read the backoff schedule — `attempts`, `retry` timestamp and last `error`.
    *
    * @return array{attempts:int, retry:int, error:string}
    */
   private function recall (): array
   {
      $file = "{$this->Certificates->path}order.json";
      if ($this->contain($file) === false || is_file($file) === false) {
         return ['attempts' => 0, 'retry' => 0, 'error' => ''];
      }

      $JSON = @file_get_contents($file, false, null, 0, 65537);
      $decoded = is_string($JSON) && strlen($JSON) <= 65536
         ? json_decode($JSON, true)
         : null;
      if (is_array($decoded) === false) {
         return ['attempts' => 0, 'retry' => 0, 'error' => ''];
      }

      $attempts = $decoded['attempts'] ?? 0;
      $retry = $decoded['retry'] ?? 0;
      $error = $decoded['error'] ?? '';

      // :
      return [
         'attempts' => is_int($attempts) ? $attempts : 0,
         'retry' => is_int($retry) ? $retry : 0,
         'error' => is_string($error) ? $error : ''
      ];
   }

   /**
    * Record a failed attempt: 60s → 5m → 15m → 1h → 6h (capped) backoff.
    * A CA-directed `Retry-After` (e.g. `rateLimited`) extends the schedule
    * when it asks for MORE patience than the ladder — never less.
    */
   private function record (int $attempts, string $error, null|int $after = null): void
   {
      $delays = [60, 300, 900, 3600, 21600];
      $delay = $delays[$attempts - 1] ?? 21600;

      if ($after !== null && $after > $delay) {
         $delay = $after;
      }

      $file = "{$this->Certificates->path}order.json";
      if ($this->contain($file) === false) {
         return; // the boundary is violated — never write through it
      }

      if (Context::prepare($this->Certificates->path) === false) {
         return; // project storage ancestors are unsafe — never operate through them
      }
      if (is_dir($this->Certificates->path) === false) {
         if (@mkdir($this->Certificates->path, 0700, true) === false && is_dir($this->Certificates->path) === false) {
            return;
         }
      }

      // ! The diagnostic is hostile input (a CA/proxy body can reach ~1 MiB
      //   and need not be UTF-8): cap it far below the 64 KiB recall() limit
      //   and substitute invalid sequences — persisting the BACKOFF must
      //   never fail because its diagnostic is unstorable
      $record = [
         'attempts' => $attempts,
         'retry' => time() + $delay,
         'error' => substr($error, 0, 2048)
      ];
      $JSON = json_encode($record, JSON_INVALID_UTF8_SUBSTITUTE);
      if (is_string($JSON) === false) {
         $record['error'] = '(diagnostic dropped: unstorable bytes)';
         $JSON = json_encode($record, JSON_INVALID_UTF8_SUBSTITUTE);
      }
      if (is_string($JSON) === false) {
         return;
      }
      $temporary = "{$file}." . bin2hex(random_bytes(8)) . '.tmp';
      $previousMask = umask(0077);
      try {
         $Handle = @fopen($temporary, 'x+b');
      }
      finally {
         umask($previousMask);
      }
      if ($Handle === false) {
         return;
      }
      $committed = false;
      try {
         $written = false;
         try {
            $length = strlen($JSON);
            $offset = 0;
            while ($offset < $length) {
               $bytes = @fwrite($Handle, substr($JSON, $offset));
               if ($bytes === false || $bytes === 0) {
                  break;
               }
               $offset += $bytes;
            }
            $written = $offset === $length
               && @fflush($Handle)
               && (!function_exists('fsync') || @fsync($Handle));
         }
         finally {
            fclose($Handle);
         }

         if ($written && @rename($temporary, $file)) {
            $committed = true;
         }
      }
      finally {
         if ($committed === false) {
            @unlink($temporary);
         }
      }
   }
}
