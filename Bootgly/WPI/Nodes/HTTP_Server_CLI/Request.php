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


use const JSON_THROW_ON_ERROR;
use const PREG_OFFSET_CAPTURE;
use function array_keys;
use function array_map;
use function array_slice;
use function base64_decode;
use function bin2hex;
use function clearstatcache;
use function count;
use function ctype_digit;
use function date;
use function explode;
use function fclose;
use function fopen;
use function hrtime;
use function intdiv;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;
use function json_validate;
use function max;
use function min;
use function parse_str;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function random_bytes;
use function rtrim;
use function str_ends_with;
use function str_replace;
use function strcspn;
use function stripos;
use function strlen;
use function strncmp;
use function strpos;
use function strrpos;
use function strspn;
use function strstr;
use function strtolower;
use function strtotime;
use function strtr;
use function substr;
use function substr_count;
use function time;
use function trim;
use function uasort;
use function unlink;
use function usort;
use Closure;
use JsonException;
use LogicException;
use Throwable;
use WeakMap;

use const Bootgly\WPI;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\Resources\Storage\Driver;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Table;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI as Server;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Chunked;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Waiting;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Authentications\Basic;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Exchange;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Frame;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Header;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Header\Cookies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session;


class Request
{
   use Redactable;


   /**
    * What the objects of a deferred snapshot cost — the cloned Request,
    * Header and Body and its ledger token (`capture()`). Measured, rounded up.
    */
   private const int SNAPSHOT = 2_048;
   /**
    * What `Response::defer()` builds around a parked snapshot — the Response
    * clone, the Fiber and its VM stack, the Cancellation, the Exchange alias
    * and observers, the reactor binding and the deadline timer. Measured on a
    * parked long-poll (PHP 8.5 & 8.6, static and non-static closures), rounded
    * up.
    */
   private const int GENERATION = 27_648;
   /** What decoded Basic credentials cost beyond their strings (`Basic`). */
   private const int CREDENTIALS = 128;
   /**
    * What decoding a JSON body can spend, for `check()`: per container (`[`,
    * `{` — an array and its 8-slot table), per object member (a 40-byte hash
    * slot, doubling, its table rounded up to whole pages), per list element
    * (a 16-byte slot, doubling, its table rounded up to whole pages) and per
    * string (its header and size-class slack; its content is counted twice —
    * a string rounds up to its size class or whole pages).
    */
   private const int CONTAINER = 400;
   private const int MEMBER = 128;
   private const int ELEMENT = 64;
   private const int STRING = 48;
   /**
    * The escapes a kept JSON key may spell its digits and minus sign with.
    */
   private const array INDEXES = [
      '\u0030' => '0', '\u0031' => '1', '\u0032' => '2', '\u0033' => '3', '\u0034' => '4',
      '\u0035' => '5', '\u0036' => '6', '\u0037' => '7', '\u0038' => '8', '\u0039' => '9',
      '\u002d' => '-', '\u002D' => '-',
   ];
   /**
    * Maximum number of entries scanned from an `Accept*` content-negotiation
    * header (H-HSC-17, CVE-2020-27223). Bounds regex scanning and sorting work
    * on attacker-crafted multi-hundred-entry quality-value headers.
    */
   private const int MAX_NEGOTIATE = 64;

   // * Config
   /** @var int Maximum file size in bytes for multipart/form-data downloads (default: 500MB) */
   public static int $maxFileSize = 500 * 1024 * 1024; // @ 500 megabytes
   /** @var int Maximum body size in bytes for non-multipart requests (default: 10MB) */
   public static int $maxBodySize = 10 * 1024 * 1024; // @ 10 megabytes
   /** @var int Maximum decoded body size in bytes for opt-in streamed HTTP/2 requests (default: 100MB) */
   public static int $maxStreamBodySize = 100 * 1024 * 1024; // @ 100 megabytes
   /**
    * Maximum wall-clock seconds allowed to receive a complete request body
    * across HTTP/1.1 (Content-Length, multipart/form-data, chunked) and HTTP/2
    * buffered/multipart paths (`null` keeps each decoder's built-in default:
    * 60 s Content-Length/multipart, 30 s chunked, 300 s HTTP/2).
    */
   public static null|int $maxBodyTime = null;
   /** @var int Maximum multipart text field size in bytes (default: 1MB) */
   public static int $maxMultipartFieldSize = 1 * 1024 * 1024; // @ 1 megabyte
   /** @var int Maximum multipart part header block size in bytes (default: 8KB) */
   public static int $maxMultipartHeaderSize = 8 * 1024; // @ 8 kilobytes
   /**
    * Maximum header field lines one HTTP/1 request may carry; more is answered
    * `431 Request Header Fields Too Large` and the connection closed. A parsed
    * field costs memory far beyond its bytes, so the count is bounded like
    * the head's size (default: 100).
    */
   public static int $maxHeaderFields = 100;
   /** @var int Maximum number of multipart text fields */
   public static int $maxMultipartFields = 1024;
   /** @var int Maximum number of multipart file parts */
   public static int $maxMultipartFiles = 1024;
   /** @var int Maximum number of byte-range members accepted from one header */
   public static int $maxRanges = 16;
   /**
    * Allowed `Host` header values (RFC 9112 §3.2 / §7.2). When non-empty,
    *   any request whose `Host` header (case-insensitive, port-agnostic)
    *   does not match is rejected with `400 Bad Request` at decode time —
    *   blocks Host-header spoofing (cache poisoning, password-reset
    *   poisoning in multi-tenant apps).
    *
    *   Each entry is a lowercase hostname WITHOUT port. Wildcard prefix
    *   `*.example.com` matches any single-label subdomain. Empty list
    *   (default) disables enforcement for backward compatibility.
    *
    * @var array<int,string>
    */
   public static array $allowedHosts = [];

   /**
    * The base URI of the Request.
    */
   public string $base = '';

   // * Data
   public protected(set) Header $Header;
   public protected(set) Body $Body;

   // \ TCP
   // / Connection
   /**
    * The application-facing IP address of the HTTP Client.
    *
    * Initialized to the TCP-level connection IP, but MAY be overwritten by the
    * `TrustedProxy` middleware from a client-supplied header (X-Forwarded-For /
    * X-Real-IP) when the connection arrives from a trusted proxy. Therefore it
    * is NOT a security-authoritative identity: a client behind (or co-located
    * with) a trusted proxy can influence it. Security decisions that must not be
    * spoofable (rate limiting, IP ACLs) should key on `$peer` instead.
    */
   public string $address = '';
   /**
    * The immutable TCP transport peer IP of the connection.
    *
    * Always the real socket peer; never altered by `TrustedProxy` or any other
    * middleware (write access is restricted via `protected(set)`). This is the
    * authoritative identity for anti-abuse controls — behind a reverse proxy it
    * is the proxy's IP, so opt into header-derived keying explicitly when the
    * forwarded chain is genuinely trusted.
    */
   public protected(set) string $peer = '';
   /**
    * The port of the HTTP Client.
    */
   public int $port = 0;
   /**
    * The server listener index that accepted this connection (`0` = primary, `1+` = extra `Listeners`).
    */
   public protected(set) int $listener = 0;
   /**
    * The local port of the server listener that accepted this connection (`0` when unbound).
    */
   public int $serverPort {
      get => ($this->port === 0 && $this->scheme === '')
         ? 0
         : (Server::$ports[$this->listener] ?? 0);
   }
   /**
    * The scheme of the Request.
    */
   public string $scheme = '';
   // | HTTP Request
   // / Header
   /**
    * The Request headers.
    *
    * @var array<string|array<string>>
    */
   public array $headers {
      get => $this->Header->fields;
   }
   /**
    * The Request method.
    *
    * Direct property (was trivial `get => $this->method` hook). Profiler showed
    * the hook accounted for ~1.6% of CPU on the static-route hot path; reads
    * dominate writes, so a hook frame per access is pure overhead.
    */
   public string $method = '';
   /**
    * The Request URI (Uniform Resource Identifier).
    *
    * Plain property (was a set-hook that invalidated the cached URI
    * derivations — the hook frame fired on every cache-hit `assume()` and
    * cost ~2.5% of worker CPU). The only writers are internal — `decode()`
    * and `assume()` — and each keeps `_URL`/`_URN`/`_query`/`_queries`
    * consistent itself. `protected(set)` makes external writes (which would
    * leave those derivations stale) a compile-time error instead of a
    * silent footgun.
    */
   public protected(set) string $URI = '';
   /**
    * The Request protocol.
    *
    * Direct property (was trivial `get => $this->protocol` hook).
    */
   public string $protocol = '';
   // ^ Resource
   /**
    * The Request URL (Uniform Resource Locator).
    */
   private null|string $_URL = null;
   public string $URL {
      get {
         $locator = $this->_URL;
         if ($locator === null) {
            $query = strpos($this->URI, '?');
            $locator = $query === false ? $this->URI : substr($this->URI, 0, $query);
            $locator = rtrim($locator, '/');
            $this->_URL = $locator;
         }

         $base = $this->base;
         if ($base && substr($locator, 0, strlen($base)) === $base) {
            // @ Return relative location
            return substr($locator, strlen($base));
         }

         return $locator;
      }
   }
   /**
    * The Request URN (Uniform Resource Name).
    */
   private null|string $_URN = null;
   public string $URN {
      get {
         if ($this->_URN !== null) {
            return $this->_URN;
         }

         $URL = $this->URL;

         // @ Extract the URN after the last slash
         $URN = substr($URL, strrpos($URL, '/') + 1);
         // ? A deferred snapshot pays for what it parses (`capture()`)
         if ($this->Bodies !== null) {
            $this->charge(Buffers::weigh(strlen($URN)));
         }

         return $this->_URN = $URN;
      }
   }
   // Host
   /**
    * The Request host.
    */
   public string $host {
      get {
         $host = $this->Header->get('Host');
         if (is_string($host)) {
            return $host;
         }
         return '';
      }
   }
   /**
    * The Request domain.
    */
   public string $domain {
      get {
         $host = $this->host;
  
         $pattern = "/(?P<domain>[a-z0-9][a-z0-9\-]{1,63}\.[a-z\.]{2,6})(:[\d]+)?$/i";
         if (preg_match($pattern, $host, $matches)) {
            return $matches['domain'];
         }

         $colon = strpos($host, ":");
         if ($colon === false) {
            return $host;
         }

         return substr($host, 0, $colon);
      }
   }
   /**
    * The Request subdomain.
    */
   public string $subdomain {
      get {
         $SLD = strstr($this->host, $this->domain, true);
         if ($SLD === false) {
            return '';
         }
         return rtrim($SLD, '.');
      }
   }
   /**
    * The Request subdomains.
    *
    * @var array<string>
    */
   public array $subdomains {
      get => explode('.', $this->subdomain);
   }
   /**
    * The Request IPs.
    *
    * @var array<string>
    */
   public array $IPs {
      get {
         // ! Always return TCP peer IP only.
         // Proxy headers (X-Forwarded-For) are handled by TrustedProxy middleware.
         return [$this->address];
      }
   }
   // Query
   /**
    * The Request query.
    */
   private null|string $_query = null;
   public string $query {
      get {
         if ($this->_query !== null) {
            return $this->_query;
         }

         $URI = $this->URI;

         $mark = strpos($URI, '?');
         $query = '';

         if ($mark !== false) {
            $query = substr($URI, $mark + 1);
         }
         // ? A deferred snapshot pays for what it parses (`capture()`)
         if ($this->Bodies !== null) {
            $this->charge(Buffers::weigh(strlen($query)));
         }

         return $this->_query = $query;
      }
   }
   /**
    * The Request queries.
    */
   /** @var array<string,string|string[]>|null */
   private null|array $_queries = null;
   /** @var array<string,string|string[]> The Request queries */
   public array $queries {
      get {
         if ($this->_queries !== null) {
            return $this->_queries;
         }

         if (static::class === self::class) {
            $query = $this->_query;
            if ($query === null) {
               $URI = $this->URI;
               $mark = strpos($URI, '?');
               $query = $mark === false ? '' : substr($URI, $mark + 1);
               // ? A deferred snapshot pays for what it parses (`capture()`)
               if ($this->Bodies !== null) {
                  $this->charge(Buffers::weigh(strlen($query)));
               }
               $this->_query = $query;
            }
         }
         else {
            $query = $this->query;
         }

         $queries = [];
         if ($query !== '') {
            parse_str($query, $queries);
         }
         // ? A deferred snapshot pays for what it parses (`capture()`)
         if ($this->Bodies !== null) {
            $this->charge(Buffers::tally($queries, Buffers::NESTED));
         }

         /** @var array<string,string|string[]> $queries */
         return $this->_queries = $queries;
      }
   }
   // / Header Cookie
   /**
    * The Request Cookies object.
    */
   public Cookies $Cookies {
      get => $this->Header->Cookies;
   }
   /**
    * The Request cookies.
    *
    * @var array<int, array<string, string>>
    */
   public array $cookies {
      get => $this->Cookies->cookies;
   }
   // / Session
   /**
    * True once the lazy `$Session` property has been built for this request.
    * Lets the server test for an active session without triggering the
    * lazy-construction get hook (which would create one on every request).
    */
   public private(set) bool $sessioned = false;
   /**
    * The Request Session.
    */
   public private(set) null|Session $Session = null {
      get {
         if ($this->Session === null) {
            // ! Build Session lazily — do NOT emit Set-Cookie here.
            //   Cookie issuance is deferred until the session is actually
            //   mutated (set/put/delete/pull/forget/flush/regenerate).
            //   Emitting on read-only access is a session-fixation primitive
            //   and a DoS surface on static assets / API probes. See
            //   Security_Audit_Report §3.
            $name = Session::resolve();
            $id = $this->Cookies->get($name);

            // ! Strict mode for client-supplied session IDs (RFC 6265 + OWASP
            //   Session Management). Two rejection paths:
            //     1. The cookie is missing or carries an ID that does not
            //        match the canonical hex format — generate a fresh ID
            //        before constructing Session.
            //     2. The format-valid ID does not resolve to an existing
            //        server-issued session file (Handler::read() failed to
            //        load any data) — rotate to a fresh ID before any
            //        first write so persistence cannot adopt an attacker-
            //        chosen ID. This closes the session-fixation primitive
            //        described in `Security_Audit_Report` Finding 6.
            $clientSupplied = $id !== ''
               && preg_match('/^[a-f0-9]{32,64}$/', $id) === 1;

            if ( ! $clientSupplied) {
               $id = bin2hex(random_bytes(16));
            }

            $Session = new Session($id);

            if ($clientSupplied && ! $Session->loaded) {
               $Session->rotate(bin2hex(random_bytes(16)));
            }

            $this->Session = $Session;
            $this->sessioned = true;
         }

         return $this->Session;
      }
   }
   // / Body
   /**
    * The Request Body input.
    */
   public string $input {
      get {
         if ($this->Body->streaming && $this->Body->streamed) {
            throw new LogicException(
               'Cannot read Request::$input on a streamed HTTP/2 request; use $Request->Body->read() inside Response::defer().'
            );
         }
         if ($this->Body->input === null) {
            // @ Materialize the raw input without calling `Body::parse()`'s
            //   discarded `json_validate()` scan (H-HSC-36) — parsing into
            //   fields is `receive()`'s job, which a read of raw bytes must not pay.
            if ($this->Header->get('Content-Type') !== null) {
               if ($this->Body->downloaded < $this->Body->length) {
                  $this->Body->waiting = true;
               }
               else {
                  $this->Body->waiting = false;
                  $this->Body->input = $this->Body->raw;
               }
            }
            $this->Body->input ??= $this->Body->raw;
         }
         return $this->Body->input ?? '';
      }
   }

   /**
    * Worker-ledger reservation covering the body this Request holds.
    *
    * Only a snapshot built by `capture()` ever owns one: the live Request is
    * emptied by `Encoder_::encode()` at the end of its cycle, while a
    * deferred Fiber keeps reading its private copy. Released by `clean()`.
    */
   private null|Bodies $Bodies = null;
   /**
    * Deferred generation owning a captured Request snapshot (`Response::defer()`).
    *
    * Stored directly instead of inserting short-lived clones into
    * `Cancellation::$Owners`; read by `Cancellation::fetch()` through the
    * class-level reader while the token remains unsettled.
    *
    * @phpstan-ignore property.unusedType (written via Response::initialize() bound closure)
    */
   private null|Cancellation $Cancellation = null;
   /**
    * Admitted exchange currently bound to this Request alias (`Exchange::admit()`).
    *
    * Stored directly instead of inserting short-lived Request snapshots into
    * a static `WeakMap`. Released by `reset()` / `assume()` when the reusable
    * connection Request moves to a new message, cleared unconditionally by
    * `__clone()`, and cleared by `Exchange::finish()` and `clean()`.
    *
    * @phpstan-ignore property.unusedType (written via Exchange bound closures)
    */
   private null|Exchange $Exchange = null;
   /**
    * @internal Backing storage for $fields.
    *
    * @var array<string, array<string>|bool|float|int|string>
    */
   private array $_fields = [];
   /**
    * @internal Backing storage for $files.
    *
    * @var array<string, array<string, bool|int|string|array<int|string, bool|int|string>>>
    */
   private array $_files = [];
   /**
    * The Request fields (parsed body for application/x-www-form-urlencoded
    * and multipart/form-data; raw decoded array for application/json).
    *
    * Dispatch is on the media type, never on the request method: a PUT, PATCH
    * or DELETE body parses exactly like the same bytes sent as POST, which is
    * what `CSRF` (form field `_token`) and `Validator(Sources::Fields)` rely
    * on. Media types `input()` cannot parse still yield `[]` — it refuses to
    * guess.
    *
    * Replaces the legacy $post property; no superglobal $_POST is used
    * anywhere in the HTTP_Server_CLI request lifecycle.
    *
    * @var array<string, array<string>|bool|float|int|string>
    */
   public array $fields {
      get {
         if ($this->Body->streaming && $this->Body->streamed) {
            throw new LogicException(
               'Cannot read Request::$fields on a streamed HTTP/2 request; use $Request->Body->read() inside Response::defer().'
            );
         }
         // ? Parse once, and only with something to parse. `length` leads
         //   because it is the cheapest test and the one that settles the
         //   body-less case in a single scalar compare — it is written by every
         //   decoder that completes a body (`decode()` for a declared
         //   Content-Length, `Decoder_Chunked` on the terminal chunk), so a GET
         //   exits here and never reaches `receive()`. A streaming body has no
         //   `raw` — `Decoder_Downloading` owns its fields.
         if ($this->Body->length > 0 && $this->_fields === [] && ! $this->Body->streaming) {
            // @ Parse once: `receive()` keeps what it parses (decoding again
            //   here held a second copy of the whole structure)
            $this->receive();
         }

         return $this->_fields;
      }
      set { $this->_fields = $value; }
   }
   /**
    * The Request files (uploaded multipart parts written to disk by the
    * streaming decoder). Replaces the legacy $_FILES superglobal.
    *
    * @var array<string, array<string, bool|int|string|array<int|string, bool|int|string>>>
    */
   public array $files {
      get {
         if ($this->Body->streaming && $this->Body->streamed) {
            throw new LogicException(
               'Cannot read Request::$files on a streamed HTTP/2 request; use $Request->Body->read() inside Response::defer().'
            );
         }

         return $this->_files;
      }
      set {
         $this->_files = $value;
         // @ Track presence so Encoder can gate clean() without a per-request
         //   destructor frame (was 7.94% of CPU on the static-route hot path).
         $this->hasFiles = $value !== [];
      }
   }
   /**
    * Set by the `files` setter when at least one uploaded file part lands in
    * `$_files`. Reset by `clean()` and by `reset()` / `__clone()`; `false`
    * on a fresh Request. Lets the Encoder gate `$Request->clean()` to a single
    * boolean check per request — most requests carry no uploads and pay zero.
    */
   public bool $hasFiles = false;

   // * Metadata
   /**
    * The request line, the header block and the body bytes (`Body->raw`) —
    * the same whether or not `input` was read.
    *
    * On HTTP/1 the header block is `Header->raw`, the field lines as
    * received. An HTTP/2 head has no raw block (`Header->raw` is `''`): its
    * field lines are built on each read from the current `Header->fields`,
    * one line per value of a repeated field — so a field removed or appended
    * since the head was decoded reads as it is now, where HTTP/1 keeps the
    * block as received.
    *
    * Not the bytes on the wire, so never forward it as a request: a chunked
    * body is held de-chunked under its `Transfer-Encoding: chunked` head, a
    * multipart body streamed to files is absent, and an HTTP/2 head is
    * built from its decoded fields.
    */
   public string $raw {
      get {
         if ($this->Body->streaming && $this->Body->streamed) {
            throw new LogicException(
               'Cannot read Request::$raw on a streamed HTTP/2 request; use $Request->Body->read() inside Response::defer().'
            );
         }
         // ! The header block: as received (HTTP/1), or the field lines of
         //   the current field map (HTTP/2, which keeps no raw block). The
         //   protocol, not `stream`, tells them apart: a clone zeroes `stream`
         //   and keeps the HTTP/2 head
         if ($this->protocol !== 'HTTP/2') {
            $head = $this->Header->raw;
         }
         else {
            $head = '';
            // @@
            foreach ($this->Header->fields as $name => $value) {
               if (is_array($value)) {
                  foreach ($value as $entry) {
                     $head .= "{$name}: {$entry}\r\n";
                  }
                  continue;
               }
               $head .= "{$name}: {$value}\r\n";
            }
         }

         $raw = <<<RAW
         {$this->method} {$this->URI} {$this->protocol}
         RAW;

         $raw .= "\r\n";
         $raw .= $head;
         $raw .= "\r\n";
         $raw .= $this->Body->raw;

         return $raw;
      }
   }
   // \ TCP
   // / Connection
   public bool $secure {
      get => $this->scheme === 'https';
   }
   // | HTTP
   // HTTP Basic Authentication
   public string $username {
      get {
         if ($this->authUsername === '') {
            $auth = $this->authenticate();
            if ($auth instanceof Basic) {
               $this->authUsername = $auth->username;
               $this->authPassword = $auth->password;
            }
         }

         return $this->authUsername;
      }
      set {
         $this->authUsername = $value;
      }
   }
   public string $password {
      get {
         if ($this->authPassword === '') {
            $auth = $this->authenticate();
            if ($auth instanceof Basic) {
               $this->authUsername = $auth->username;
               $this->authPassword = $auth->password;
            }
         }

         return $this->authPassword;
      }
      set {
         $this->authPassword = $value;
      }
   }
   // HTTP Bearer Authentication
   /**
    * Bearer token extracted from the `Authorization` header.
    *
    * The value is resolved lazily and cached per request. Assigning this
    * property lets tests or middleware inject a token without reparsing
    * headers.
    */
   public string $token {
      get {
         if ($this->authTokenParsed === false) {
            $authorization = $this->Header->get('Authorization');
            if (is_string($authorization) && stripos($authorization, 'Bearer ') === 0) {
               $token = trim(substr($authorization, 7));
               // ? A deferred snapshot pays for what it parses (`capture()`)
               if ($this->Bodies !== null) {
                  $this->charge(Buffers::weigh(strlen($token)));
               }
               $this->authToken = $token;
            }

            $this->authTokenParsed = true;
         }

         return $this->authToken;
      }
      set {
         $this->authToken = $value;
         $this->authTokenParsed = true;
      }
   }
   // HTTP Content Negotiation (RFC 7231 section-5.3)
   /** @var array<string> */
   public array $types {
      get {
         $types = $this->negotiate(with: self::ACCEPTS_TYPES);
         return $types;
      }
   }
   public string $type {
      get => $this->types[0] ?? '';
   }

   /** @var array<string> */
   public array $languages {
      get {
         $languages = $this->negotiate(with: self::ACCEPTS_LANGUAGES);
         return $languages;
      }
   }
   public string $language {
      get => $this->languages[0] ?? '';
   }
   /**
    * Language ranges the client refused with `q=0` (RFC 9110 §12.4.2:
    * "not acceptable") in the last parsed `Accept-Language` header —
    * refreshed by every `$languages` read. Wildcard negotiation honors
    * them (`Language::negotiate($Request->languages, $Request->exclusions)`).
    *
    * @var array<string>
    */
   public private(set) array $exclusions = [];

   /** @var array<string> */
   public array $charsets {
      get {
         $charsets = $this->negotiate(with: self::ACCEPTS_CHARSETS);
         return $charsets;
      }
   }
   public string $charset {
      get => $this->charsets[0] ?? '';
   }

   /** @var array<string> */
   public array $encodings {
      get {
         $encodings = $this->negotiate(with: self::ACCEPTS_ENCODINGS);
         return $encodings;
      }
   }
   public string $encoding {
      get => $this->encodings[0] ?? '';
   }

   // HTTP Caching Specification (RFC 7234)
   public bool $fresh {
      get => $this->freshen();
   }
   public bool $stale {
      get => ! $this->fresh;
   }

   // # Arrival timestamps — restamped per request by `reset()` / `assume()`
   //   (one `time()` call; the date strings derive lazily on first read).
   /**
    * The Request arrival date (`Y-m-d`), derived from `$time`.
    */
   private null|string $_on = null;
   public string $on {
      get => $this->_on ??= date('Y-m-d', $this->time);
   }
   /**
    * The Request arrival clock time (`H:i:s`), derived from `$time`.
    */
   private null|string $_at = null;
   public string $at {
      get => $this->_at ??= date('H:i:s', $this->time);
   }
   /**
    * The Request arrival Unix timestamp.
    */
   public protected(set) int $time = 0;
   public static int $multiparts = 0;
   /**
    * Authenticated principal exposed by router authentication guards.
    */
   public mixed $identity = null;
   /**
    * Verified authentication claims exposed by token-based guards.
    *
    * @var array<string,mixed>
    */
   public array $claims = [];
   /**
    * Verified token headers exposed by token-based guards.
    *
    * @var array<string,mixed>
    */
   public array $tokenHeaders = [];
   /**
    * Per-request user attributes. Undeclared property writes
    * (`$Request->foo = …`) land here via `__set` — the class no longer allows
    * dynamic properties, so no hidden state can survive the per-request scrub
    * (cross-connection AND same-connection contamination become structurally
    * impossible: the scrub is a single `$this->attributes = []` write).
    *
    * @var array<string,mixed>
    */
   public array $attributes = [];
   /**
    * Whether an SSE stream reads this live Request while it runs (`pin()`):
    * the encoder then keeps its head after the response head is written.
    */
   public private(set) bool $pinned = false;
   // @ Connection management
   public bool $closeConnection = false;
   // @ HTTP/2 stream id carried by this Request (0 = HTTP/1.x). Written only
   //   by the HTTP/2 dispatch path — never on the HTTP/1.1 hot path, so
   //   `assume()` / `__clone()` stay byte-identical.
   public int $stream = 0;

   private string $authUsername = '';
   /**
    * Backing store of `$password` — masked in a debug dump.
    */
   #[Secret]
   private string $authPassword = '';
   private bool $authParsed = false;
   private null|Basic $AuthCredentials = null;
   /**
    * Cached Bearer token parsed from the Authorization header — masked in a
    * debug dump.
    */
   #[Secret]
   private string $authToken = '';
   private bool $authTokenParsed = false;
   /**
    * Monotonic per-instance mirror of `Decoder_::$Tainted[$this]` so keep-alive
    * deferred exits skip repeated WeakMap writes after the first taint.
    * Fits in the existing 768 B Zend MM bin (0 B `CON-1M` delta).
    *
    * @phpstan-ignore property.onlyWritten (read/written via Encoder_::$FastDeferred bound closure)
    */
   private bool $tainted = false;
   /**
    * Lazy per-request `json_validate()` verdict cache (`WeakMap<self, array{0: string, 1: bool}>`),
    * populated ONLY for large (`> fast-skip cutoff`) JSON bodies that pass `check()`.
    * Keeps `Request` at 37 backed properties (0 B delta on `connections-1m`), releases
    * automatically when HTTP/2 or deferred `Request` objects leave scope, and never pins
    * 413-rejected bodies in static worker memory (H-HSC-36).
    *
    * @var null|WeakMap<self, array{0: string, 1: bool}>
    */
   private static null|WeakMap $ValidatedJson = null;
   /** @var null|Closure(Packages, Decoder, int): void */
   private static null|Closure $MarkBody = null;
   /** @var null|Closure(object, array<string, string|array<int, string>>, string): void */
   private static null|Closure $LoadHeader = null;
   /** @var null|Closure(object): void */
   private static null|Closure $PurgeHeader = null;
   /** @var null|Closure(object): bool */
   private static null|Closure $HeaderDirty = null;
   /** @var null|Closure(object): void */
   private static null|Closure $QuarantineHeader = null;
   //   Reference alias to `Packages::$rebound`, bound once per worker so
   //   `adopt()`/`decode()` short-circuit `$Package instanceof Connection`
   //   without invoking the virtual `$Connection` getter unless rebound.
   private static bool $rebound = false;
   private static bool $reboundBound = false;
   //   Reference aliases to `Exchange::$tracked`, `Cancellation::$tracked`,
   //   and `Header::$objects`, bound once per worker so `reset()` and
   //   `assume()` skip cross-class WeakMap / Header clears while unused.
   private static bool $exchangeSnapshots = false;
   private static bool $cancellationOwners = false;
   private static bool $headerObjects = false;
   private static bool $bodyActive = false;
   private static int $bodySpecialized = 0;
   /**
    * Whether the immediately following `clone $this` originated in `capture()`.
    */
   private static bool $capturing = false;


   public function __construct ()
   {
      if (self::$reboundBound === false) {
         self::bind();
      }
      // ! Every other slot is declared with its default — the HTTP/2 decoder
      //   builds one Request per stream, and a write that repeats a declared
      //   default costs a typed-property store each.
      $this->Header = new Header;
      $this->Body = new Body;
      // TODO pre-defined filters
      // $this->Filter->sanitize(...) | $this->Filter->validate(...)

      // * Metadata
      $this->time = time();
   }

   // @ Undeclared property access → per-request attribute bag. Dynamic
   //   properties are intentionally disallowed on Request: they are the one
   //   mutation surface a per-request scrub cannot enumerate. The bag keeps
   //   the `$Request->foo = …` API working while making the scrub a single
   //   array write (see tests/Security/03.01 / 08.01 leak probes).
   public function __set (string $name, mixed $value): void
   {
      $this->attributes[$name] = $value;
   }
   public function __get (string $name): mixed
   {
      return $this->attributes[$name] ?? null;
   }
   public function __isset (string $name): bool
   {
      return isSet($this->attributes[$name]);
   }
   public function __unset (string $name): void
   {
      unset($this->attributes[$name]);
   }

   /**
    * Capture this admitted request for deferred execution.
    *
    * Normal cloning intentionally scrubs per-request state because it is the
    * Decoder cache-template path. A deferred snapshot instead preserves the
    * authentication/session/application state that was admitted while still
    * deep-cloning the mutable Header and Body subobjects via __clone().
    *
    * The snapshot is charged to the worker memory budget for what it keeps
    * while parked — its body, its copy of the head and what is parsed from
    * it, measured: what is already parsed when it is taken, and what the
    * deferred work parses later (body fields, cookies, query vars, refused
    * languages, credentials) when that is built — and released by `clean()`. A snapshot, or a
    * later parse, that does not fit throws `Decoders\Bodies\Refusal`.
    */
   public function capture (): self
   {
      self::$capturing = true;
      try {
         $Captured = clone $this;
      }
      catch (Throwable $Error) { // @phpstan-ignore catch.neverThrown (__clone() may throw)
         self::$capturing = false;

         throw $Error;
      }
      self::$capturing = false;

      // @ Transfer active streamed-body reader link onto the captured Body
      //   so the deferred Fiber reads the stream even after Encoder_::encode()
      //   scrubs and detaches the live per-connection Request.
      if ($this->Body->streaming && $this->Body->streamed) {
         $this->Body->share($Captured->Body);
      }

      // @ Carry the admitted exchange into this private deferred snapshot.
      //   The live per-connection Request may be reused while the captured
      //   alias keeps the earlier exchange independently reachable.
      if ($this->Exchange !== null) {
         if ($this->Exchange->finished === false) {
            $Captured->Exchange = $this->Exchange;
            $this->Exchange->alias($Captured);
         }
      }
      else {
         Exchange::share($this, $Captured);
      }

      // @ This snapshot is the ONE body retainer a scrub cannot cover:
      //   `Encoder_::encode()` empties the live Request the moment the
      //   synchronous cycle ends, while the deferred work legitimately reads
      //   this copy until its Fiber finishes. Charge it to the same worker
      //   ledger that bounds every other in-memory body — otherwise parked
      //   deferrals are the one way to hold request bodies that no ceiling
      //   can see. Released by `clean()` (and by the reservation's own
      //   destructor if the snapshot is simply dropped).
      $Bodies = new Bodies;
      //   It also keeps its own copy of the head — the live Request drops
      //   its copy once answered (`shed()`) — and what was parsed from it;
      //   what the deferred work parses later (body fields, cookies, query
      //   vars, refused languages, credentials) is charged when it is built
      //   (`charge()`).
      if ($Bodies->hold($Captured->weigh()) === false) {
         $Bodies->release();

         throw new Refusal(Bodies::REFUSAL);
      }
      //   A body of half a transport read or more may be that read, adopted
      //   whole (`Packages::READ`). Check `$Body->streaming` first so streamed
      //   HTTP/2 `Raw\Stream` never triggers `Stream::__get('raw')`.
      $held = ($this->Body->streaming && $this->Body->streamed) ? 0 : strlen($this->Body->raw);
      if ($held > 0) {
         $footprint = Buffers::weigh(
            $held >= intdiv(Packages::READ, 2) ? max($held, Packages::READ) : $held
         );
         if ($Bodies->reserve($held, $footprint) === false) {
            $Bodies->release();

            throw new Refusal(Bodies::REFUSAL);
         }
      }
      $Captured->Bodies = $Bodies;
      //   Its head hands the token to the cookie jar when the deferred work
      //   builds one: a jar built here only to carry it would refer back to
      //   the head, a cycle every deferral left to the collector
      $Captured->Header->Bodies = $Bodies;

      return $Captured;
   }

   /**
    * Release the fixed deferred-generation reservation (`SNAPSHOT` +
    * `GENERATION`) from the Inbound bodies share once a streaming response
    * commits its head (`Response::open()`), leaving any retained HTTP/1 head
    * fields and buffered request body bytes accounted (`H-HSC-8`).
    *
    * @internal
    *
    * @return int Bytes released from `Shares::Inbound`.
    */
   public function relax (): int
   {
      // :
      return $this->Bodies?->relax(self::SNAPSHOT + self::GENERATION) ?? 0;
   }

   /**
    * Charge a deferred snapshot `$bytes` more of what it parsed from its head
    * after it was taken; refuse the parse when they do not fit.
    *
    * @throws Refusal
    */
   private function charge (int $bytes): void
   {
      // ?
      if ($this->Bodies?->grow($bytes) === false) {
         throw new Refusal(Bodies::REFUSAL);
      }
   }

   /**
    * Weigh what this deferred snapshot keeps when it is taken: its own
    * objects and the generation parked around it, its copy of the HTTP/1
    * head and URI (an HTTP/2 stream keeps its head charged itself) and
    * everything already parsed from the request — routed path, query and its
    * vars, refused languages, body fields, file records and credentials — at
    * their allocator footprint (`Buffers`).
    */
   private function weigh (): int
   {
      // ! The snapshot's own objects and its parked generation
      $bytes = self::SNAPSHOT + self::GENERATION;

      // @ The head and the URI (HTTP/1 only)
      if ($this->stream === 0) {
         $bytes += $this->Header->weigh()
            + Buffers::weigh(strlen($this->URI));
      }

      // @ What was parsed from the request — skip empty slots (0 bytes)
      if ($this->_URL !== null && $this->_URL !== '') {
         $bytes += Buffers::weigh(strlen($this->_URL));
      }
      if ($this->_URN !== null && $this->_URN !== '') {
         $bytes += Buffers::weigh(strlen($this->_URN));
      }
      if ($this->_query !== null && $this->_query !== '') {
         $bytes += Buffers::weigh(strlen($this->_query));
      }
      if ($this->authToken !== '') {
         $bytes += Buffers::weigh(strlen($this->authToken));
      }
      if ($this->authUsername !== '') {
         $bytes += Buffers::weigh(strlen($this->authUsername));
      }
      if ($this->authPassword !== '') {
         $bytes += Buffers::weigh(strlen($this->authPassword));
      }
      if ($this->_queries !== null && $this->_queries !== []) {
         $bytes += Buffers::tally($this->_queries, Buffers::NESTED);
      }
      if ($this->exclusions !== []) {
         $bytes += Buffers::tally($this->exclusions);
      }
      if ($this->_fields !== []) {
         $bytes += Buffers::tally($this->_fields);
      }
      if ($this->_files !== []) {
         $bytes += Buffers::tally($this->_files);
      }
      if ($this->claims !== []) {
         $bytes += Buffers::tally($this->claims);
      }
      if ($this->tokenHeaders !== []) {
         $bytes += Buffers::tally($this->tokenHeaders);
      }

      // :
      return $bytes;
   }

   public function __clone ()
   {
      if (self::$capturing) {
         self::$capturing = false;

         // @ Deferred snapshot (`capture()`): keep admitted per-request state
         //   (fields, files, auth, claims, attributes, stream, Session) while
         //   detaching per-instance lifecycle handles and deep-cloning mutable
         //   Body/Header sub-objects.
         if ($this->Bodies !== null) {
            $this->Bodies = null;
         }
         if ($this->Cancellation !== null) {
            $this->Cancellation = null;
         }
         $this->Exchange = null;
         $this->pinned = false;
         $this->tainted = false;

         $this->Body = clone $this->Body;
         $this->Header = clone $this->Header;

         return;
      }

      // @ Per-request data: never bleed across cached connections.
      //   Required by tests/Security/03.01 (cross-connection state leak) and
      //   Router/Middlewares/tests/11.1 (auth metadata reset on clone).
      //
      // !! KEEP THESE RESETS UNCONDITIONAL. Wrapping them in `if (… !== …)`
      //   guards to skip writes on the (common) clean-template clone path
      //   measured a ~2.2x THROUGHPUT REGRESSION (717k → 320k req/s) on the
      //   static-route benchmark. `__clone` is on the tracing-JIT hot trace
      //   of the request loop; data-dependent branches here trigger trace
      //   side-exits that blacklist the whole root trace (opcache.jit:
      //   jit_hot_side_exit=8, jit_blacklist_root_trace=16) and deopt the
      //   entire pipeline to the interpreter. Branchless straight-line writes
      //   keep the trace JIT-compiled. See docs/reports/implementations/
      //   Profile.WPI_HTTP_Server_CLI.HotPath.md §10.
      $this->Bodies = null;
      $this->Cancellation = null;
      $this->Exchange = null;
      $this->_fields = [];
      $this->_files = [];
      $this->hasFiles = false;
      $this->authUsername = '';
      $this->authPassword = '';
      $this->authParsed = false;
      $this->AuthCredentials = null;
      $this->authToken = '';
      $this->authTokenParsed = false;
      $this->identity = null;
      $this->claims = [];
      $this->tokenHeaders = [];
      $this->exclusions = [];
      $this->attributes = [];
      $this->pinned = false;
      $this->stream = 0;
      $this->tainted = false;

      $this->sessioned = false;
      $this->Session = null;

      // ! Deep-clone mutable sub-objects so handler/middleware mutations on
      //   this Request (e.g. `$Request->Body->raw = ...`) do NOT contaminate
      //   the Decoder_ L1 cache template and bleed into future connections
      //   that send byte-identical headers.
      //   See tests/Security/08.01-decoder_cache_shallow_clone_subobject_bleed.Test.php
      $this->Body = clone $this->Body;
      $this->Header = clone $this->Header;
   }
   /**
    * Reset this per-connection instance for a fresh miss decode.
    *
    * The cache-miss path decodes INTO the connection-owned Request instead
    * of allocating one per request. `decode()` overwrites every
    * decode-derived member on its own (method, URI, protocol, connection
    * truth, Header via define/adopt), so this scrub covers exactly what
    * `decode()` does NOT rewrite: the per-request accumulators (mirror of
    * the `__clone`/`assume` lists), the Router-written `base`, the URI
    * derivations (hygiene for Incomplete exits) and the FULL Body — a
    * body-less decode writes only `Body->position`, so a previous POST body
    * would otherwise leak into the next request, and a stale
    * `length > downloaded` pair would flip `Body->parse()` back into
    * `waiting` and hang the connection behind a forever-deferred response.
    *
    * !! KEEP THIS STRAIGHT-LINE AND UNCONDITIONAL — same tracing-JIT
    *   constraint as `__clone` (see its comment: data-dependent branches
    *   here deopt the whole request pipeline, 717k → 320k req/s).
    *
    * NOTE: arrival timestamps are restamped here (`$time` + lazy `on`/`at`
    *   memos) — the reused instance reports each request's own arrival
    *   time.
    */
   public function reset (): void
   {
      if (self::$reboundBound === false) {
         self::bind();
      }

      // ! Release active Exchange and clear object-holding slots in a single
      //   conditional pass so clean slots pay zero typed-property stores and
      //   any displaced destructor triggers cold `drain()`.
      $hadObjects = false;
      if ($this->Exchange !== null) {
         $hadObjects = true;
         Exchange::release($this);
      }

      // @ Per-request data (mirror of the __clone / assume lists).
      if ($this->Bodies !== null) {
         $hadObjects = true;
         $this->Bodies = null;
      }
      if ($this->Cancellation !== null) {
         $hadObjects = true;
         $this->Cancellation = null;
      }
      if ($this->_fields !== []) {
         $hadObjects = true;
         $this->_fields = [];
      }
      if ($this->_files !== []) {
         $hadObjects = true;
         $this->_files = [];
      }
      $this->hasFiles = false;
      $this->authUsername = '';
      $this->authPassword = '';
      $this->authParsed = false;
      if ($this->AuthCredentials !== null) {
         $hadObjects = true;
         $this->AuthCredentials = null;
      }
      $this->authToken = '';
      $this->authTokenParsed = false;
      if ($this->identity !== null) {
         $hadObjects = true;
         $this->identity = null;
      }
      if ($this->claims !== []) {
         $hadObjects = true;
         $this->claims = [];
      }
      if ($this->tokenHeaders !== []) {
         $hadObjects = true;
         $this->tokenHeaders = [];
      }
      $this->exclusions = [];
      if ($this->attributes !== []) {
         $hadObjects = true;
         $this->attributes = [];
      }
      $this->pinned = false;
      $this->stream = 0;

      if ($this->sessioned) {
         $hadObjects = true;
         $this->sessioned = false;
         $this->Session = null;
      }
      if ($this->Header->Bodies !== null) {
         $hadObjects = true;
         $this->Header->Bodies = null;
      }
      if (self::$ValidatedJson !== null) {
         unset(self::$ValidatedJson[$this]);
         if (count(self::$ValidatedJson) === 0) {
            self::$ValidatedJson = null;
         }
      }

      // @ Decode state `decode()` does not rewrite on its own.
      $this->base = '';
      $this->_URL = null;
      $this->_URN = null;
      $this->_query = null;
      $this->_queries = null;

      // @ Arrival timestamps — per-request semantics on the reused instance.
      $this->time = time();
      $this->_on = null;
      $this->_at = null;

      $this->Body->reset();

      $customHeader = $this->Header::class !== Header::class;
      if (self::$headerObjects || $customHeader) {
         $this->Header->clear();
      }
      if (
         $hadObjects
         || self::$headerObjects
         || $customHeader
         || (self::$bodySpecialized > 0 && $this->Body::class !== Body::class)
         || $this->Exchange !== null // @phpstan-ignore notIdentical.alwaysFalse (destructors during scrub may re-admit Exchange)
         || self::$exchangeSnapshots
         || self::$cancellationOwners
      ) {
         if (self::$bodySpecialized > 0 && $this->Body::class !== Body::class) {
            $this->restore();
         }
         $this->drain();
      }
   }

   /**
    * Cold convergent drain for displaced/re-admitted Exchange, WeakMap
    * registries, and mid-scrub destructor re-arming during `reset()`,
    * `assume()`, `decode()`, and `adopt()`, quarantining >8-round loops so
    * nothing leaks into Tenant B.
    */
   private function drain (bool $assuming = false): void
   {
      /** @var Closure(object): bool $HeaderDirty */
      $HeaderDirty = self::$HeaderDirty;
      $customHeader = $this->Header::class !== Header::class;
      $rounds = 0;
      do {
         $changed = false;
         if ($this->Exchange !== null) {
            Exchange::release($this);
            $changed = true;
         }
         if (self::$exchangeSnapshots && Exchange::untrack($this, $this->Header, $this->Body)) {
            $changed = true;
         }
         if (self::$cancellationOwners && Cancellation::unlink($this, $this->Header, $this->Body)) {
            $changed = true;
         }

         $slotsDirty = $this->Bodies !== null
            || $this->Cancellation !== null
            || $this->_fields !== []
            || $this->_files !== []
            || $this->hasFiles
            || $this->authUsername !== ''
            || $this->authPassword !== ''
            || $this->authParsed
            || $this->AuthCredentials !== null
            || $this->authToken !== ''
            || $this->authTokenParsed
            || $this->identity !== null
            || $this->claims !== []
            || $this->tokenHeaders !== []
            || $this->exclusions !== []
            || $this->attributes !== []
            || $this->pinned
            || $this->sessioned
            || ($this->Body->streaming && $this->Body->streamed)
            || (self::$bodySpecialized > 0 && $this->Body::class !== Body::class)
            || $this->Body->raw !== ''
            || $this->Body->input !== null
            || $this->Header->Bodies !== null
            || ((self::$headerObjects || $customHeader) && $HeaderDirty($this->Header))
            || (
               $assuming === false
               && (
                  $this->base !== ''
                  || $this->stream !== 0
                  || $this->_URL !== null
                  || $this->_URN !== null
                  || $this->_query !== null
                  || $this->_queries !== null
                  || $this->_on !== null
                  || $this->_at !== null
                  || $this->Body->length !== null
                  || $this->Body->downloaded !== null
                  || $this->Body->position !== null
                  || $this->Body->waiting
                  || $this->Body->streaming
               )
            );

         if ($slotsDirty) {
            $changed = true;
            $this->Bodies = null;
            $this->Cancellation = null;
            $this->_fields = [];
            $this->_files = [];
            $this->hasFiles = false;
            $this->AuthCredentials = null;
            $this->identity = null;
            $this->claims = [];
            $this->tokenHeaders = [];
            $this->attributes = [];
            $this->sessioned = false;
            $this->Session = null;
            if (self::$ValidatedJson !== null) {
               unset(self::$ValidatedJson[$this]);
               if (count(self::$ValidatedJson) === 0) {
                  self::$ValidatedJson = null;
               }
            }
            if (self::$headerObjects || $customHeader || $this->Header->Bodies !== null) {
               $this->Header->clear();
            }
            $this->authUsername = '';
            $this->authPassword = '';
            $this->authParsed = false;
            $this->authToken = '';
            $this->authTokenParsed = false;
            $this->exclusions = [];
            $this->pinned = false;
            $this->base = '';
            $this->stream = 0;
            $this->_URL = null;
            $this->_URN = null;
            $this->_query = null;
            $this->_queries = null;
            $this->_on = null;
            $this->_at = null;
            if ($assuming) {
               if ($this->Body->streaming || (self::$bodySpecialized > 0 && $this->Body::class !== Body::class)) {
                  $this->restore();
               }
               else {
                  $this->Body->raw = '';
                  $this->Body->input = null;
               }
            }
            else {
               if (self::$bodySpecialized > 0 && $this->Body::class !== Body::class) {
                  $this->restore();
               }
               $this->Body->reset();
            }
         }
      }
      while ($changed && ++$rounds < 8);

      if ($changed) {
         $this->quarantine();
      }
   }

   /**
    * Quarantine every surviving object-holding slot after 8 convergence passes
    * BEFORE clearing them so refcount stays >= 1 and no further destructor can
    * execute or re-arm state into the next request.
    */
   private function quarantine (): void
   {
      if ($this->Exchange !== null) {
         Throwables::quarantine($this->Exchange);
         $this->Exchange = null;
      }
      if (self::$exchangeSnapshots) {
         Exchange::untrack($this, $this->Header, $this->Body, true);
      }
      if (self::$cancellationOwners) {
         Cancellation::unlink($this, $this->Header, $this->Body, true);
      }
      if ($this->Bodies !== null) {
         Throwables::quarantine($this->Bodies);
         $this->Bodies = null;
      }
      if ($this->Cancellation !== null) {
         Throwables::quarantine($this->Cancellation);
         $this->Cancellation = null;
      }
      if (count($this->_fields) !== 0) {
         Throwables::quarantine($this->_fields);
         $this->_fields = [];
      }
      if (count($this->_files) !== 0) {
         Throwables::quarantine($this->_files);
         $this->_files = [];
      }
      if ($this->AuthCredentials !== null) {
         Throwables::quarantine($this->AuthCredentials);
         $this->AuthCredentials = null;
      }
      if ($this->identity !== null) {
         Throwables::quarantine($this->identity);
         $this->identity = null;
      }
      if (count($this->claims) !== 0) {
         Throwables::quarantine($this->claims);
         $this->claims = [];
      }
      if (count($this->tokenHeaders) !== 0) {
         Throwables::quarantine($this->tokenHeaders);
         $this->tokenHeaders = [];
      }
      if (count($this->attributes) !== 0) {
         Throwables::quarantine($this->attributes);
         $this->attributes = [];
      }
      if ($this->sessioned) {
         Throwables::quarantine($this->Session);
         $this->sessioned = false;
         $this->Session = null;
      }
      if (self::$headerObjects || $this->Header->Bodies !== null || $this->Header::class !== Header::class) {
         /** @var Closure(object): void $QuarantineHeader */
         $QuarantineHeader = self::$QuarantineHeader;
         $QuarantineHeader($this->Header);
      }
      if (self::$ValidatedJson !== null) {
         unset(self::$ValidatedJson[$this]);
         if (count(self::$ValidatedJson) === 0) {
            self::$ValidatedJson = null;
         }
      }
      $this->hasFiles = false;
      $this->authUsername = '';
      $this->authPassword = '';
      $this->authParsed = false;
      $this->authToken = '';
      $this->authTokenParsed = false;
      $this->exclusions = [];
      $this->pinned = false;
      $this->base = '';
      $this->stream = 0;
      $this->_URL = null;
      $this->_URN = null;
      $this->_query = null;
      $this->_queries = null;
      $this->_on = null;
      $this->_at = null;
      if (self::$bodySpecialized > 0 && $this->Body::class !== Body::class) {
         $this->restore();
      }
      $this->Body->reset();
   }

   /**
    * Detach any streamed HTTP/2 reader and replace a `Raw\Stream`
    * specialization with a plain `Raw\Body` for pooled reuse.
    */
   private function restore (): void
   {
      $Body = $this->Body;
      $Body->detach();
      if ($Body::class !== Body::class) {
         $this->Body = new Body;
      }
      else {
         $Body->raw = '';
         $Body->input = null;
      }
   }

   /**
    * Clear decode-derived head, credentials, session, attributes, body, and
    * connection metadata on cold Incomplete, Rejected, or h2c-switch exits so
    * a pooled Request reused across connections never exposes a previous
    * connection's state.
    */
   private function clear (): void
   {
      if (self::$reboundBound === false) {
         self::bind();
      }
      if ($this->hasFiles) {
         $this->clean();
      }

      // ! SEC-R5-2: release Exchange and clear object-holding slots strictly
      //   before `scrub()`/`shed()`/`Body->reset()`, then purge Header and
      //   converge via `drain()` whenever any object, WeakMap, or custom
      //   Header was present so Incomplete/Rejected/h2c exits leave zero
      //   Tenant A state behind for a later `decode()`.
      $hadObjects = false;
      if ($this->Exchange !== null) {
         $hadObjects = true;
         Exchange::release($this);
      }
      if ($this->Bodies !== null) {
         $hadObjects = true;
         $this->Bodies = null;
      }
      if ($this->Cancellation !== null) {
         $hadObjects = true;
         $this->Cancellation = null;
      }
      if ($this->_fields !== []) {
         $hadObjects = true;
         $this->_fields = [];
      }
      if ($this->_files !== []) {
         $hadObjects = true;
         $this->_files = [];
      }
      $this->hasFiles = false;
      if ($this->AuthCredentials !== null) {
         $hadObjects = true;
         $this->AuthCredentials = null;
      }
      if ($this->identity !== null) {
         $hadObjects = true;
         $this->identity = null;
      }
      if ($this->claims !== []) {
         $hadObjects = true;
         $this->claims = [];
      }
      if ($this->tokenHeaders !== []) {
         $hadObjects = true;
         $this->tokenHeaders = [];
      }
      if ($this->attributes !== []) {
         $hadObjects = true;
         $this->attributes = [];
      }
      if ($this->sessioned) {
         $hadObjects = true;
         $this->sessioned = false;
         $this->Session = null;
      }
      if ($this->Header->Bodies !== null) {
         $hadObjects = true;
         $this->Header->Bodies = null;
      }

      $this->scrub();
      $this->Body->reset();
      $this->shed();
      $this->base = '';
      $this->address = '';
      $this->peer = '';
      $this->port = 0;
      $this->listener = 0;
      $this->scheme = '';
      $this->method = '';
      $this->protocol = '';
      $this->closeConnection = false;

      $Header = $this->Header;
      if (
         $hadObjects
         || self::$headerObjects
         || $Header->Bodies !== null
         || $Header::class !== Header::class
         || $this->Exchange !== null
         || self::$exchangeSnapshots
         || self::$cancellationOwners
      ) {
         /** @var Closure(object): void $PurgeHeader */
         $PurgeHeader = self::$PurgeHeader;
         $PurgeHeader($Header);
         $this->drain();
      }
   }

   /** Alias `Packages::$rebound` and registry presence flags once per worker process. */
   private static function bind (): void
   {
      self::$reboundBound = true;
      Exchange::watch(self::class);
      Exchange::watch(Header::class);
      Exchange::watch(Body::class);
      Cancellation::watch(self::class);
      Cancellation::watch(Header::class);
      Cancellation::watch(Body::class);
      $Ref = Closure::bind(
         static function & (): bool {
            return Packages::$rebound;
         },
         null,
         Packages::class
      );
      self::$rebound = &$Ref();
      $ExchangeRef = Closure::bind(
         static function & (): bool {
            return Exchange::$tracked;
         },
         null,
         Exchange::class
      );
      self::$exchangeSnapshots = &$ExchangeRef();
      $CancellationRef = Closure::bind(
         static function & (): bool {
            return Cancellation::$tracked;
         },
         null,
         Cancellation::class
      );
      self::$cancellationOwners = &$CancellationRef();
      $HeaderObjectsRef = Closure::bind(
         static function & (): bool {
            return Header::$objects;
         },
         null,
         Header::class
      );
      self::$headerObjects = &$HeaderObjectsRef();
      $BodyActiveRef = Closure::bind(
         static function & (): bool {
            return Body::$active;
         },
         null,
         Body::class
      );
      self::$bodyActive = &$BodyActiveRef();
      $BodySpecializedRef = Closure::bind(
         static function & (): int {
            return Body::$specialized;
         },
         null,
         Body::class
      );
      self::$bodySpecialized = &$BodySpecializedRef();
      $HeaderDirty = Closure::bind(
         static function (object $Header): bool {
            /** @var Header $Header */
            return $Header->fields !== []
               || isSet($Header->Cookies)
               || $Header->Bodies !== null
               || $Header->raw !== ''
               || $Header->built;
         },
         null,
         Header::class
      );
      self::$HeaderDirty = $HeaderDirty;
      $QuarantineHeader = Closure::bind(
         static function (object $Header): void {
            /** @var Header $Header */
            if (isSet($Header->Cookies)) {
               Throwables::quarantine($Header->Cookies);
               unset($Header->Cookies);
            }
            if ($Header->Bodies !== null) {
               Throwables::quarantine($Header->Bodies);
               $Header->Bodies = null;
            }
            if ($Header->fields !== []) {
               Throwables::quarantine($Header->fields);
               $Header->fields = [];
            }
            $Header->raw = '';
            $Header->length = 0;
            $Header->built = false;
         },
         null,
         Header::class
      );
      self::$QuarantineHeader = $QuarantineHeader;
      self::$PurgeHeader = Closure::bind(
         static function (object $Header) use ($HeaderDirty, $QuarantineHeader): void {
            /** @var Header $Header */
            $rounds = 0;
            do {
               $Header->raw = '';
               $Header->length = 0;
               $Header->built = false;
               $Header->clear();
               $dirty = $HeaderDirty($Header);
            }
            while ($dirty && ++$rounds < 8);

            if ($dirty) {
               $QuarantineHeader($Header);
            }
         },
         null,
         Header::class
      );
      // ! Zero `use (...)` captures so PHP's tracing JIT compiles this closure
      //   instead of falling back to `ZEND_BIND_STATIC` on every HTTP/1.1 miss.
      self::$LoadHeader = Closure::bind(
         /** @param array<string, string|array<int, string>> $fields */
         static function (object $Header, array $fields, string $raw): void {
            /** @var Header $Header */
            $Header->raw = $raw;
            $Header->length = strlen($raw);
            $Header->fields = $fields;
            $Header->built = true;
         },
         null,
         Header::class
      );
   }

   /**
    * Drop completed request payload retained by the synchronous cycle.
    *
    * Decode metadata stays intact for the active decoder, while body bytes
    * and parsed fields are released together. Keep this unconditional and
    * straight-line: the encoder calls it for every completed or deferred
    * request so an idle keep-alive peer cannot park unreserved payload.
    * The head stays: the route cache still reads it after this runs, and
    * `shed()` drops it once nothing does.
    */
   final public function scrub (): void
   {
      $Body = $this->Body;
      if ($Body->streaming || (self::$bodySpecialized > 0 && $Body::class !== Body::class)) {
         $this->restore();
      }
      else {
         $Body->raw = '';
         $Body->input = null;
      }
      $this->_fields = [];
      if (self::$ValidatedJson !== null) {
         unset(self::$ValidatedJson[$this]);
         if (count(self::$ValidatedJson) === 0) {
            self::$ValidatedJson = null;
         }
      }
   }

   /**
    * Pin this live Request for an SSE stream that reads it while it runs: an
    * SSE response takes no snapshot, so the encoder keeps the head the
    * stream's callbacks read through the Request they capture (`shed()` is
    * skipped). On HTTP/1.1 the stream holds its connection, which serves no
    * other request while it runs; on HTTP/2 the connection keeps serving its
    * other streams, each on a Request of its own that never touches this one.
    */
   public function pin (): void
   {
      $this->pinned = true;
   }

   /**
    * Check that this request's body can be decoded within the bodies share
    * of the worker memory budget (half of `maxWorkerPendingBytes`).
    *
    * A JSON body decodes into arrays that can spend fifty times its bytes —
    * `[[0],[0],…]` of 1 MB kills a 128M worker — so before any handler reads
    * it, an upper bound of its decode is taken and a body over the share is
    * refused (`413`). Its strings are emptied first, so the brackets, commas
    * and colons inside them do not count, and a body over the quick bound
    * (`price()`) is priced container by container (`walk()`); a repeated key
    * is never priced below what PHP keeps of it. Invalid JSON — NDJSON, concatenated or
    * compressed bodies — passes: `input()` decodes nothing from it. Other
    * media types parse within PHP's own limits (`max_input_vars`,
    * `max_input_nesting_level`).
    */
   public function check (): bool
   {
      if ($this->Body->streaming && $this->Body->streamed) {
         return true;
      }

      // ? Only a JSON body decodes into a structure larger than its bytes
      $type = $this->Header->get('Content-Type');
      if ($type === null || stripos($type, 'json') === false) {
         return true;
      }

      // !
      $raw = $this->Body->raw;
      $share = intdiv(Server::$maxWorkerPendingBytes, 2);

      // ? Fast-skip for small JSON bodies under a normal worker budget (H-HSC-36):
      //   PHP's worst-case JSON decode amplification peaks around ~110x per
      //   input byte (`[[[[...0...]]]]` at depth 510: ~216 B per 2-byte `[]`,
      //   ~66x sparse integer-key objects, ~54x `[[0],…]`). When
      //   `200 * strlen($raw) + 2 MiB <= $share` (<= ~153 KiB at the default
      //   64 MiB budget), any decode is mathematically guaranteed to stay far
      //   within `$share` (~1.9x margin), sparing both `json_validate()` and PCRE.
      if ($share >= 4_194_304 && strlen($raw) <= intdiv($share - 2_097_152, 200)) {
         return true;
      }

      // ? Invalid JSON decodes into nothing (`input()` validates it first);
      //   cache the verdict per-Request in a lazy WeakMap by exact string
      //   identity so `input()` never rescans and 413-refused payloads are
      //   never retained in static memory.
      $cached = self::$ValidatedJson !== null ? (self::$ValidatedJson[$this] ?? null) : null;
      if ($cached !== null && $cached[0] === $raw) {
         $valid = $cached[1];
      }
      else {
         $valid = json_validate($raw);
      }
      if ($valid === false) {
         self::$ValidatedJson ??= new WeakMap;
         self::$ValidatedJson[$this] = [$raw, false];

         return true;
      }

      // ! The structure: every string emptied to `""` — but a key of up to 20
      //   digits and minus signs (escaped or not), which may be an index
      //   (`walk()`). Escaped backslashes, then escaped quotes, become two
      //   bytes that are no digit, so every quote left delimits a string and
      //   a key that held them is never kept: one linear pass, with nothing
      //   to backtrack
      $shape = strpos($raw, '\\') === false
         ? $raw
         : str_replace(['\\\\', '\\"'], '__', $raw);
      $shape = preg_replace(
         '/"((?:[0-9-]|\\\\u00(?:3[0-9]|2[dD])){1,20}+)"(?=\\s*+:)|"[^"]*+"/',
         '"$1"',
         $shape
      );
      // ? PCRE failed: refuse what cannot be priced
      if ($shape === null) {
         if (self::$ValidatedJson !== null) {
            unset(self::$ValidatedJson[$this]);
            if (count(self::$ValidatedJson) === 0) {
               self::$ValidatedJson = null;
            }
         }

         return false;
      }
      $content = strlen($raw) - strlen($shape);

      // ? Under the quick bound — which prices no object begun as a list (a
      //   first key from `0` to `7`): such a body is left to the walk
      if (
         preg_match('/\\{\\s*+"(?:[0-7]|\\\\u003[0-7])"/', $shape) === 0
         && self::price($shape, $content) <= $share
      ) {
         self::$ValidatedJson ??= new WeakMap;
         self::$ValidatedJson[$this] = [$raw, true];

         return true;
      }
      // ? Over the least the walk prices — a non-empty array and its 8-slot
      //   table, and a 16-byte slot per value — so the walk is spared
      $containers = substr_count($shape, '[') + substr_count($shape, '{');
      //   (empty ones are shared: counted exactly, whitespace inside or not)
      $empty = strcspn($shape, " \t\r\n") === strlen($shape)
         ? substr_count($shape, '[]') + substr_count($shape, '{}')
         : (int) preg_match_all('/\\[\\s*+\\]|\\{\\s*+\\}/', $shape);
      $filled = $containers - $empty;
      $least = max(216 * $filled, 72 * $filled + 16 * substr_count($shape, ','));
      if ($least > $share) {
         if (self::$ValidatedJson !== null) {
            unset(self::$ValidatedJson[$this]);
            if (count(self::$ValidatedJson) === 0) {
               self::$ValidatedJson = null;
            }
         }

         return false;
      }

      if (self::walk($shape, $content) > $share) {
         if (self::$ValidatedJson !== null) {
            unset(self::$ValidatedJson[$this]);
            if (count(self::$ValidatedJson) === 0) {
               self::$ValidatedJson = null;
            }
         }

         return false;
      }

      self::$ValidatedJson ??= new WeakMap;
      self::$ValidatedJson[$this] = [$raw, true];

      // :
      return true;
   }

   /**
    * Price the decode of a JSON structure at a glance: `CONTAINER` per `[`
    * or `{`, `MEMBER` per object member, `ELEMENT` per other value, `STRING`
    * per string, twice its `$content` bytes and once the structure's bytes.
    * Sound only while no object begins as a list (`walk()`).
    */
   private static function price (string $shape, int $content): int
   {
      // !
      $containers = substr_count($shape, '[') + substr_count($shape, '{');
      $members = substr_count($shape, ':');
      $values = $containers + substr_count($shape, ',');
      $strings = intdiv(substr_count($shape, '"'), 2);

      // :
      return $containers * self::CONTAINER
         + $members * self::MEMBER
         + max(0, $values - $members) * self::ELEMENT
         + $strings * self::STRING
         + 2 * $content
         + strlen($shape);
   }

   /**
    * Walk a JSON structure (strings emptied) container by container and price
    * each one as PHP builds it: an empty one is the shared empty array; any
    * other is an array and its table — at least 8 slots, doubling to fit its
    * values, 16 bytes a slot for a list, 40 for an object — at its allocator
    * footprint (`Buffers::weigh()`), pages included. An object whose first
    * key is kept (digits) may begin as a list: its table is followed key by
    * key (`Buffers\Table`) — a repeated index replaces its value, as in PHP;
    * any other repeated key counts as another one. Strings are priced as in
    * `price()`.
    */
   private static function walk (string $shape, int $content): int
   {
      // !
      $bytes = intdiv(substr_count($shape, '"'), 2) * self::STRING
         + 2 * $content
         + strlen($shape);
      $length = strlen($shape);
      // ! The open containers, innermost last: where each opened, whether it
      //   is an object, its table when its first key is kept, and the commas
      //   seen directly inside it
      $opens = [];
      $objects = [];
      $Tables = [];
      $commas = [];
      $depth = 0;
      $last = 0;
      $offset = strcspn($shape, '[]{}');

      // @@ Bracket to bracket: the commas between two brackets belong to the
      //    innermost container open there
      while ($offset < $length) {
         $char = $shape[$offset];
         if ($depth > 0) {
            $commas[$depth - 1] += substr_count($shape, ',', $last, $offset - $last);
            // @ The keys of an object that may begin as a list, in order —
            //   the strings a colon follows; a kept one is an index when PHP
            //   reads it as one
            $Table = $Tables[$depth - 1];
            if ($Table !== null) {
               $at = $last + strcspn($shape, '"', $last, $offset - $last);
               while ($at < $offset) {
                  $end = (int) strpos($shape, '"', $at + 1);
                  $next = $end + 1 + strspn($shape, " \t\r\n", $end + 1);
                  if ($shape[$next] === ':') {
                     $key = substr($shape, $at + 1, $end - $at - 1);
                     if (strpos($key, '\\') !== false) {
                        $key = strtr($key, self::INDEXES);
                     }
                     // ? An index is no string: its key costs nothing
                     if ($key !== '' && (string) (int) $key === $key) {
                        $bytes -= self::STRING;
                        $key = (int) $key;
                     }
                     $Table->fill($key);
                  }
                  $at = $end + 1 + strcspn($shape, '"', $end + 1, $offset - $end - 1);
               }
            }
         }
         $last = $offset + 1;

         if ($char === '[' || $char === '{') {
            $opens[$depth] = $offset;
            $objects[$depth] = $char === '{';
            // ? A first key kept non-empty: follow the table
            $first = $offset + 1 + strspn($shape, " \t\r\n", $offset + 1);
            $Tables[$depth] = $char === '{'
               && $shape[$first] === '"'
               && $shape[$first + 1] !== '"'
                  ? new Table
                  : null;
            $commas[$depth] = 0;
            $depth++;
         }
         else if ($depth > 0) {
            $depth--;
            $open = $opens[$depth];
            // ? Nothing between the brackets but whitespace: the empty array
            $first = $open + 1 + strspn($shape, " \t\r\n", $open + 1);
            if ($first < $offset) {
               $values = $commas[$depth] + 1;
               $size = 8;
               while ($size < $values) {
                  $size <<= 1;
               }
               $table = match (true) {
                  $Tables[$depth] !== null => $Tables[$depth]->bytes,
                  $objects[$depth] => $size * 40,
                  default => $size * 16 + 8
               };
               $bytes += 56 + Buffers::weigh(max(1, $table - 32));
            }
         }

         $offset += 1 + strcspn($shape, '[]{}', $offset + 1);
      }

      // :
      return $bytes;
   }

   /**
    * Drop the head of a request whose response is written: its raw block,
    * field map and parsed cookies, the URI and every derivation of it, and
    * the credentials decoded from it.
    *
    * An idle keep-alive connection otherwise keeps its last parsed head —
    * up to twenty times the bytes the peer sent, a bearer token or a Basic
    * password included — outside every ledger until its next request. The
    * encoder calls it once the response no longer reads the head (after the
    * route cache stored or skipped it), and only for a head this Request
    * owns: a decode template shares it. Method, protocol, framing, Body
    * metadata, Session and attributes stay.
    *
    * !! KEEP THIS STRAIGHT-LINE AND UNCONDITIONAL — same tracing-JIT
    *   constraint as `assume()`.
    */
   final public function shed (): void
   {
      // ! Clear object-holding slots BEFORE Header::clear() and scalar auth
      //   clears so destructors on credentials/identity/claims/tokenHeaders
      //   cannot re-populate Header or scalar auth fields after clear (CORR-R3-4).
      $this->AuthCredentials = null;
      $this->identity = null;
      $this->claims = [];
      $this->tokenHeaders = [];

      $this->Header->clear();
      $this->URI = '';
      $this->_URL = null;
      $this->_URN = null;
      $this->_query = null;
      $this->_queries = null;
      $this->exclusions = [];

      $this->authUsername = '';
      $this->authPassword = '';
      $this->authParsed = false;
      $this->AuthCredentials = null;
      $this->authToken = '';
      $this->authTokenParsed = false;
   }

   /**
    * Assume a decoded template Request on this per-connection instance.
    *
    * Replaces the per-request `clone $template` of the Decoder_ L1 cache-hit
    * path: every decode-derived member is overwritten from the template and
    * every per-request member is scrubbed, so NOTHING from the previous
    * request served on this connection can survive — including handler
    * mutations on `Body`/`Header` (overwritten field-by-field; COW keeps the
    * template untouched) and undeclared writes (confined to `$attributes` by
    * `__set` and reset here in one write).
    *
    * !! KEEP THIS STRAIGHT-LINE AND UNCONDITIONAL — same tracing-JIT
    *   constraint as `__clone` (see its comment: data-dependent branches here
    *   deopt the whole request pipeline, 717k → 320k req/s).
    *
    * NOTE: arrival timestamps are restamped here (`$time` + lazy `on`/`at`
    *   memos) — adopted requests carry their own arrival time, never the
    *   template's.
    */
   public function assume (self $Template, Connection $Connection): void
   {
      if (self::$reboundBound === false) {
         self::bind();
      }

      // ! Release active Exchange and clear object-holding slots in a single
      //   conditional pass strictly BEFORE Tenant B's template and connection
      //   truth are installed.
      $hadObjects = false;
      if ($this->Exchange !== null) {
         $hadObjects = true;
         Exchange::release($this);
      }

      // @ Per-request state — scrub FIRST.
      if ($this->Bodies !== null) {
         $hadObjects = true;
         $this->Bodies = null;
      }
      if ($this->Cancellation !== null) {
         $hadObjects = true;
         $this->Cancellation = null;
      }
      if ($this->_fields !== []) {
         $hadObjects = true;
         $this->_fields = [];
      }
      if ($this->_files !== []) {
         $hadObjects = true;
         $this->_files = [];
      }
      $this->hasFiles = false;
      $this->authUsername = '';
      $this->authPassword = '';
      $this->authParsed = false;
      if ($this->AuthCredentials !== null) {
         $hadObjects = true;
         $this->AuthCredentials = null;
      }
      $this->authToken = '';
      $this->authTokenParsed = false;
      if ($this->identity !== null) {
         $hadObjects = true;
         $this->identity = null;
      }
      if ($this->claims !== []) {
         $hadObjects = true;
         $this->claims = [];
      }
      if ($this->tokenHeaders !== []) {
         $hadObjects = true;
         $this->tokenHeaders = [];
      }
      $this->exclusions = [];
      if ($this->attributes !== []) {
         $hadObjects = true;
         $this->attributes = [];
      }
      $this->pinned = false;

      if ($this->sessioned) {
         $hadObjects = true;
         $this->sessioned = false;
         $this->Session = null;
      }
      if ($this->Header->Bodies !== null) {
         $hadObjects = true;
         $this->Header->Bodies = null;
      }
      if (self::$ValidatedJson !== null) {
         unset(self::$ValidatedJson[$this]);
         if (count(self::$ValidatedJson) === 0) {
            self::$ValidatedJson = null;
         }
      }

      $customHeader = $this->Header::class !== Header::class;
      if (self::$headerObjects || $customHeader) {
         $this->Header->clear();
      }
      if (
         $hadObjects
         || self::$headerObjects
         || $customHeader
         || (self::$bodySpecialized > 0 && $this->Body::class !== Body::class)
         || $this->Exchange !== null // @phpstan-ignore notIdentical.alwaysFalse (destructors during scrub may re-admit Exchange)
         || self::$exchangeSnapshots
         || self::$cancellationOwners
      ) {
         $this->drain(assuming: true);
      }

      // @ Decode-derived state — overwrite from the template.
      $this->base = $Template->base;
      $this->method = $Template->method;
      $this->URI = $Template->URI;
      // @ URI derivations: copy the template's — they are either null
      //   (decode does not derive) or valid derivations of the IDENTICAL
      //   URI bytes just assumed. Unconditional copy keeps this straight-line.
      $this->_URL = $Template->_URL;
      $this->_URN = $Template->_URN;
      $this->_query = $Template->_query;
      $this->_queries = $Template->_queries;
      $this->protocol = $Template->protocol;
      $this->closeConnection = $Template->closeConnection;
      // @ HTTP/2 stream id: templates are always HTTP/1.x (h2 Requests are
      //   never pooled) — unconditional zero write keeps this straight-line.
      $this->stream = 0;

      // @ Arrival timestamps — per-request semantics on the reused instance
      //   (never the template's creation time).
      $this->time = time();
      $this->_on = null;
      $this->_at = null;

      $this->Header->assume($Template->Header);
      $this->Body->assume($Template->Body);

      // @ Connection truth — re-set every request: TrustedProxy may have
      //   overwritten `address`/`scheme` on the previous request of this
      //   connection. `peer` is the immutable transport IP (never proxy-mutated).
      $this->address = $Connection->ip;
      $this->peer = $Connection->ip;
      $this->port = $Connection->port;
      $this->listener = $Connection->listener;
      $this->scheme = $Connection->encrypted ? 'https' : 'http';
   }

   /**
    * Check a host value (`uri-host [":" port]`) against `$allowedHosts`.
    *
    * Case-insensitive, port-agnostic. Wildcard prefix `*.example.com`
    * matches a single-label subdomain. An empty allowlist allows everything.
    */
   public static function allow (string $host): bool
   {
      // ? Enforcement disabled
      if (static::$allowedHosts === []) {
         return true;
      }

      // ! Strip port (RFC 9110 §7.2). IPv6 literals are bracketed;
      //   for name hosts use the last colon.
      $host = strtolower($host);
      if ($host !== '' && $host[0] === '[') {
         $rb = strpos($host, ']');
         $name = $rb === false ? $host : substr($host, 0, $rb + 1);
      }
      else {
         $colon = strrpos($host, ':');
         $name = $colon === false ? $host : substr($host, 0, $colon);
      }

      // @@
      foreach (static::$allowedHosts as $entry) {
         if ($entry === $name) {
            return true;
         }
         // Wildcard prefix `*.example.com` matches `a.example.com` only.
         if (
            strlen($entry) > 2
            && $entry[0] === '*' && $entry[1] === '.'
            && str_ends_with($name, substr($entry, 1))
            && strpos($name, '.', 0) === strlen($name) - (strlen($entry) - 1)
         ) {
            return true;
         }
      }

      // :
      return false;
   }

   /**
    * Adopt a decoded HTTP/2 stream head + body on this Request.
    *
    * The HTTP/2 decoder (`Decoders\Decoder_HTTP2`) builds one fresh Request
    * per stream — never pooled through `assume()` — and fills every
    * decode-derived member here, mirroring the HTTP/1.1 `decode()` block.
    * The head has no raw block: the fresh Header keeps `raw === ''` and
    * `length === 0`, and `$Request->raw` builds its field lines from the
    * adopted field map when it is read.
    *
    * @param array<string, string|array<int, string>> $fields lowercased field map
    */
   public function adopt (
      Packages $Package,
      string $method,
      string $URI,
      array $fields,
      string $body,
      int $stream
   ): void
   {
      if (self::$reboundBound === false) {
         self::bind();
      }
      // ! SEC-R4-2 / SEC-R4-4: purge any prior Tenant A head state strictly
      //   BEFORE installing Tenant B's connection, method, URI, stream, Body,
      //   or Header so a displaced destructor cannot observe or forge Tenant B
      //   and HTTP/2 heads always start with `raw === ''` / `length === 0`.
      $Header = $this->Header;
      /** @var Closure(object): bool $HeaderDirty */
      $HeaderDirty = self::$HeaderDirty;
      if ($Header::class !== Header::class || $HeaderDirty($Header)) {
         /** @var Closure(object): void $PurgeHeader */
         $PurgeHeader = self::$PurgeHeader;
         $PurgeHeader($Header);
         $this->drain();
         if ($HeaderDirty($Header)) {
            $PurgeHeader($Header);
         }
      }
      $Connection = (self::$rebound === false && $Package instanceof Connection)
         ? $Package
         : $Package->Connection;
      // # Request
      $IP = $Connection->ip;
      // address (application-facing; TrustedProxy may overwrite it)
      $this->address = $IP;
      // peer (immutable TCP transport IP; never proxy-mutated)
      $this->peer = $IP;
      // port
      $this->port = $Connection->port;
      // listener
      $this->listener = $Connection->listener;
      // scheme (transport truth, like HTTP/1.1)
      $this->scheme = $Connection->encrypted ? 'https' : 'http';
      // @@
      $this->method = $method;
      $this->URI = $URI;
      if ($this->_URL !== null) {
         $this->_URL = null;
      }
      if ($this->_URN !== null) {
         $this->_URN = null;
      }
      if ($this->_query !== null) {
         $this->_query = null;
      }
      if ($this->_queries !== null) {
         $this->_queries = null;
      }
      $this->protocol = 'HTTP/2';
      $this->stream = $stream;

      // @ Framing is stream-scoped in HTTP/2 — no connection-close decision here
      if ($this->closeConnection !== false) {
         $this->closeConnection = false;
      }

      // # Request Header
      // ! No raw block: HPACK carries none, so `Header->raw` keeps its `''`
      //   and `Header->length` its `0`; `$Request->raw` builds the field
      //   lines from the field map when it is read.
      //   Public `Request::adopt()` accepts untrusted `$fields`, so route
      //   through `Header::adopt()` (flips `Header::$objects` & pre-clears)
      //   rather than trusted `self::$LoadHeader` (SEC-R3-4).
      $this->Header->adopt($fields);

      // # Request Body
      if (self::$bodySpecialized > 0 && $this->Body::class !== Body::class) {
         $this->restore();
      }
      $Body = $this->Body;
      $Body->detach();
      if ($Body->input !== null) {
         $Body->input = null;
      }
      if ($Body->waiting !== false) {
         $Body->waiting = false;
      }
      if ($Body->streaming !== false) {
         $Body->streaming = false;
      }
      if ($body === '') {
         if ($Body->raw !== '') {
            $Body->raw = '';
         }
         $Body->length = 0;
         $Body->downloaded = 0;
         $Body->position = 0;
      }
      else {
         $length = strlen($body);
         $Body->raw = $body;
         $Body->length = $length;
         $Body->downloaded = $length;
         $Body->position = 0;
      }
   }

   /**
    * Get a single query parameter as a string (type-safe).
    *
    * @param string $key The query parameter name.
    * @param string $default The default value if the key is missing or not a scalar.
    *
    * @return string
    */
   public function query (string $key, string $default = ''): string
   {
      $value = $this->queries[$key] ?? null;

      if ($value === null || is_array($value)) {
         return $default;
      }

      return (string) $value;
   }

   // # Raw
   /**
    * Decode the Request raw received
    *
    * @param Packages $Package
    * @param string $buffer
    * @param int $size
    *
    * @return States
    */
   public function decode (Packages $Package, string &$buffer, int $size): States
   {
      if (self::$reboundBound === false) {
         self::bind();
      }

      // ? HTTP/2 cleartext prior knowledge (RFC 9113 §3.3): Decoder_ carries
      //   short ambiguous first-read prefixes under the HTTP/1.1 head-read
      //   deadline until all 24 preface octets arrive. Once 24 bytes are
      //   present and start with `PRI * HTTP/2.0`, this commits the connection
      //   to HTTP/2 so Decoder_HTTP2 validates the full 24-byte preface. Over
      //   TLS, HTTP/2 is chosen by ALPN alone (RFC 9113 §3.2).
      if ($buffer[0] === 'P' && $size >= 24 && Server::$enableHTTP2 && strncmp($buffer, HTTP2::PREFACE, 14) === 0) {
         $Connection = (self::$rebound === false && $Package instanceof Connection)
            ? $Package
            : $Package->Connection;
         if (
            $Connection->writes === 0
            && $Connection->encrypted === false
            && (Server::$modes[$Connection->listener] ?? Server::$protocols) !== Protocols::HTTP1
         ) {
            $this->clear();
            $Decoder = new Decoder_HTTP2;
            $Package->Decoder = $Decoder;
            $Package->decoded = $Decoder;
            return $Decoder->decode($Package, $buffer, $size);
         }
      }

      // @ Centralized HTTP/1.1 framing parse (Recommendation #1).
      //   A SINGLE linear scan over the request head produces the canonical
      //   `Frame` value object: request line, lowercased fields map, and
      //   every framing decision (CL / TE / Expect / Content-Type /
      //   Connection / Host duplicate). On rejection the parser has already
      //   called `$Package->reject()` (which sets `$Package->rejected`) and
      //   returns `null`. Incomplete buffers also return `null` (no reject)
      //   so we wait for more bytes — the two cases are disambiguated via
      //   `$Package->rejected` (Recommendation #2).
      $Frame = Frame::parse($Package, $buffer, $size);
      if ($Frame === null) {
         $this->clear();
         $Package->consumed = 0;
         return $Package->rejected ? States::Rejected : States::Incomplete;
      }

      // ! SEC-R4-2 / SEC-R4-4: purge any prior Tenant A head objects strictly
      //   BEFORE writing Tenant B's Body, connection truth, method, URI, or
      //   Header so a displaced Header/Cookies destructor can never observe or
      //   forge Tenant B's fields. Zero cost on clean hot HTTP/1.1 traffic.
      $Header = $this->Header;
      $customHeader = $Header::class !== Header::class;
      if (self::$headerObjects || $Header->Bodies !== null || $customHeader) {
         /** @var Closure(object): bool $HeaderDirty */
         $HeaderDirty = self::$HeaderDirty;
         if ($customHeader || $HeaderDirty($Header)) {
            /** @var Closure(object): void $PurgeHeader */
            $PurgeHeader = self::$PurgeHeader;
            $PurgeHeader($Header);
            $this->drain();
            if ($HeaderDirty($Header)) {
               $PurgeHeader($Header);
            }
         }
      }

      $separator_position = $Frame->separatorPosition;
      $length = $separator_position + 4;
      $header_raw = $Frame->headerRaw;
      $protocol = $Frame->protocol;

      // @ Body decoder dispatch — fed entirely from `Frame` framing decisions.
      if ($Frame->chunked) {
         $this->Body->waiting = true;
         $this->Body->length = 0;

         $Decoder = new Decoder_Chunked;
         $Decoder->init();
         $Decoder->Request = $this;
         // ? Multipart: hand the de-chunked body to the multipart parser on
         //   the terminal chunk, the way a complete Content-Length body is
         //   handed below — `Decoder_Chunked` sorts before that parser.
         if ($Frame->multipartBoundary !== '') {
            $boundary = $Frame->multipartBoundary;
            $Decoder->Parser = function (Packages $Package, string $body) use ($boundary): bool {
               $length = strlen($body);
               $this->Body->downloaded = 0;
               $this->Body->length = $length;
               $this->Body->waiting = true;
               $this->Body->streaming = true;

               $Multipart = new Decoder_Downloading;
               $Multipart->init($boundary);
               $Multipart->Request = $this;

               // @@ One transport read at a time, as a Content-Length body
               //    arrives: the parser copies the rest of its input per part,
               //    so a whole body at once would cost parts × body size.
               $offset = 0;
               do {
                  $slice = substr($body, $offset, Packages::READ);
                  $offset += strlen($slice);
                  $State = $Multipart->decode($Package, $slice, strlen($slice));
               } while ($State === States::Incomplete && $offset < $length);

               if ($State === States::Complete) {
                  return true;
               }

               // ? Fail closed: a parse that neither completed nor refused
               //   cannot route as an empty request.
               if ($Package->rejected === false) {
                  $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
               }

               return false;
            };
         }
         // ! Installed (and charged) at the end of this decode, after the
         //   body bytes this read already carries were decoded inline.
         $Chunked = $Decoder;
      }
      else {
         $Chunked = null;
      }

      // @ Expect: 100-continue — write the interim response only after
      //   `Frame::parse()` has validated CL bound and rejected the
      //   Expect+chunked combo. Socket I/O stays out of the parser.
      //   Through the ordered writer: it queues behind a response still
      //   draining on this connection instead of landing inside it. A
      //   connection that closes once drained skips it (RFC 9110 §10.1.1
      //   lets a server omit it): its body is never read.
      $Connection = (self::$rebound === false && $Package instanceof Connection)
         ? $Package
         : $Package->Connection;
      if ($Frame->expectContinue && $protocol !== 'HTTP/1.0' && $Package->closeAfterDrain === false) {
         // ? `false`: abort() already closed the connection.
         if ($Package->writing($Connection->Socket, null, "HTTP/1.1 100 Continue\r\n\r\n") === false) {
            $this->clear();
            $Package->consumed = 0;
            return States::Rejected;
         }
      }

      // @ Body buffer setup when Content-Length is known.
      if ($Frame->contentLength !== null) {
         $content_length = $Frame->contentLength;
         $length += $content_length;

         $multipartBoundary = $Frame->multipartBoundary;
         $isMultipart = $multipartBoundary !== '';

         if ($content_length > 0) {
            // @ Check if HTTP content is not empty
            if ($size >= $separator_position + 4) {
               $initialBody = substr($buffer, $separator_position + 4, $content_length);
               $initialLength = strlen($initialBody);
            }
            else {
               $initialBody = '';
               $initialLength = 0;
            }

            // @ Use streaming decoder for multipart/form-data
            if ($isMultipart) {
               if ($initialLength >= $content_length) {
                  // @ Complete body available: process immediately via streaming decoder
                  $this->Body->downloaded = $initialLength;
                  $this->Body->length = $content_length;
                  $this->Body->waiting = true;
                  $this->Body->streaming = true;

                  $Decoder = new Decoder_Downloading;
                  $Decoder->init($multipartBoundary);
                  $Decoder->Request = $this;
                  // @ Simulate decode call with the full body data.
                  // @ Body is fully consumed here; do NOT attach the decoder
                  // to the Connection — the next request on the same
                  // connection must dispatch through the shared entry
                  // decoder, never through this consumed multipart decoder
                  // (its uploads live on THIS Request and are cleaned by
                  // `clean()` in the Encoder's finally).
                  if ($Decoder->decode($Package, $initialBody, $initialLength) !== States::Complete) {
                     $this->clear();
                     $Package->consumed = 0;
                     return States::Rejected;
                  }
               }
               else {
                  // @ Incomplete body: set streaming decoder for subsequent chunks
                  $this->Body->downloaded = $initialLength;
                  $this->Body->waiting = true;
                  $this->Body->streaming = true;

                  $Decoder = new Decoder_Downloading;
                  $Decoder->init($multipartBoundary);
                  $Decoder->Request = $this;

                  // ? The decoder keeps this parsed head until the body
                  //   completes, so it draws on the same budget the body will.
                  if ($Decoder->Bodies->hold(Frame::weigh($Frame->headerRaw, $Frame->fields)) === false) {
                     $Decoder->Bodies->release();
                     $this->Body->waiting = false;
                     $this->clear();
                     $Package->consumed = 0;
                     $Package->reject("HTTP/1.1 503 Service Unavailable\r\n\r\n");
                     return States::Rejected;
                  }

                  if ($initialBody !== '') {
                     $Decoder->feed($initialBody);

                     // ? `feed()` retains everything from the boundary onward,
                     //   so a head that arrives WITH its first body bytes lands
                     //   the whole slice in the decoder before any append path
                     //   runs. Charge it here or it never draws on the budget.
                     if ($Decoder->charge() === false) {
                        $this->Body->waiting = false;
                        $this->clear();
                        $Package->consumed = 0;
                        $Package->reject("HTTP/1.1 503 Service Unavailable\r\n\r\n");
                        return States::Rejected;
                     }
                  }

                  $Package->Decoder = $Decoder;
                  self::mark($Package, $Decoder, $initialLength);
               }
            }
            else {
               // @ Non-multipart: buffer in memory (original behavior)
               $this->Body->raw = $initialBody;
               $this->Body->downloaded = $initialLength;

               if ($content_length > $this->Body->downloaded) {
                  $this->Body->waiting = true;
                  $Waiting = new Decoder_Waiting;
                  $Waiting->init();
                  $Waiting->Request = $this;
                  // ? The slice already taken from this read — and the parsed
                  //   head the decoder keeps — are retained for as long as the
                  //   body stays unfinished, so they draw on the same worker
                  //   budget its continuations will.
                  if (
                     $Waiting->Bodies->hold(Frame::weigh($Frame->headerRaw, $Frame->fields)) === false
                     || $Waiting->Bodies->reserve($initialLength, Buffers::weigh($initialLength)) === false
                  ) {
                     $Waiting->Bodies->release();
                     $this->Body->raw = '';
                     $this->Body->waiting = false;
                     $this->clear();
                     $Package->consumed = 0;
                     $Package->reject("HTTP/1.1 503 Service Unavailable\r\n\r\n");
                     return States::Rejected;
                  }
                  $Package->Decoder = $Waiting;
                  self::mark($Package, $Waiting, $initialLength);
               }
            }
         }

         $this->Body->length = $content_length;
      }

      // @ Set Request
      // # Request
      // address (application-facing; TrustedProxy may overwrite it)
      $this->address = $Connection->ip;
      // peer (immutable TCP transport IP; never proxy-mutated)
      $this->peer = $Connection->ip;
      // port
      $this->port = $Connection->port;
      // listener
      $this->listener = $Connection->listener;
      // scheme
      $this->scheme = $Connection->encrypted ? 'https' : 'http';
      // @@
      // method
      $this->method = $Frame->method;
      // URI
      $this->URI = $Frame->URI;
      // ! Invalidate URI derivations (URI is a plain property now — no
      //   set-hook). decode() normally runs on a fresh instance where these
      //   are already null; the explicit reset keeps re-decodes (unit tests,
      //   future reuse) correct. Cold path — never on the L1 cache hit.
      $this->_URL = null;
      $this->_URN = null;
      $this->_query = null;
      $this->_queries = null;
      // protocol
      $this->protocol = $protocol;

      // @ Host allowlist enforcement (audit #10).
      //   `Frame::parse()` already rejected duplicate Host and a missing Host
      //   on HTTP/1.1. Allowlist enforcement is decoupled because it depends
      //   on a static config and is opt-in (default: empty list).
      //   Hot-path guard: `static::$allowedHosts === []` short-circuits.
      if (static::$allowedHosts !== [] && $Frame->hostValue !== '') {
         if (static::allow($Frame->hostValue) === false) {
            $this->clear();
            $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
            $Package->consumed = 0;
            return States::Rejected;
         }
      }

      // @ Connection management (RFC 9112 §9.3) — already decided by Frame.
      $this->closeConnection = $Frame->closeConnection;

      // # Request Header
      // raw & fields — prior head objects were already purged above before any
      // Tenant B Body/connection/URI fields were written (SEC-R4-2).
      if ($customHeader === false) {
         /** @var Closure(object, array<string, string|array<int, string>>, string): void $LoadHeader */
         $LoadHeader = self::$LoadHeader;
         $LoadHeader($Header, $Frame->fields, $header_raw);
      }
      else {
         $Header->adopt($Frame->fields);
         $Header->define(raw: $header_raw);
      }

      // # Request Body
      $this->Body->position = $separator_position + 4;

      // @ return Request length
      $Package->consumed = $length;

      // ? Chunked body: decode what this read already carries inline, as a
      //   complete Content-Length body is — a body that completes here
      //   holds nothing past this read, so it never draws on the worker
      //   budget nor stays installed.
      if ($Chunked !== null) {
         if ($size > $length) {
            $State = $Chunked->decode($Package, substr($buffer, $length), $size - $length);

            if ($State === States::Complete) {
               // ! The decoder reported its wire cursor; the head precedes it
               $Package->consumed += $length;
               return States::Complete;
            }
            if ($State === States::Rejected) {
               $this->clear();
               return States::Rejected;
            }

            // ! Incomplete: the decoder kept every byte after the head
            $Package->consumed = $size;
         }

         // ? The body outlives this read: the decoder keeps it, and this
         //   parsed head, until it completes, so both draw on the budget.
         if ($Chunked->charge(Frame::weigh($Frame->headerRaw, $Frame->fields)) === false) {
            $Chunked->disconnect();
            $this->clear();
            $Package->consumed = 0;
            $Package->reject("HTTP/1.1 503 Service Unavailable\r\n\r\n");
            return States::Rejected;
         }
         // @ Decoder_Chunked implements Feeding, so TCP_Server_CLI pipelines
         //   every later byte into it exactly once.
         $Package->Decoder = $Chunked;
         self::mark($Package, $Chunked, $Chunked->totalSize);
      }

      return States::Complete;
   }

   /**
    * Receive the input data from the request.
    *
    * Parsing is strictly dispatched on the `Content-Type` media-type. A body
    * declared `application/json` MUST NOT silently fall through to
    * `parse_str()` on parse failure — otherwise an attacker can submit an
    * invalid-JSON / valid-urlencoded payload to inject arbitrary keys into
    * `$Request->fields` (mass-assignment, CSRF-token confusion, `_method`
    * override). An unknown / missing Content-Type yields `[]`.
    *
    * @return array<string>|null
    */
   public function input (): array|null
   {
      $input = $this->input;
      if ($input === '') {
         return [];
      }

      $contentType = $this->Header->get('Content-Type') ?? '';

      // @ JSON — strict: on parse failure, return []; never reinterpret.
      if ($contentType !== '' && stripos($contentType, 'json') !== false) {
         // ? Reuse `check()`'s verdict by exact string identity (`===`), or
         //   skip `json_validate()` when `$input` is mathematically guaranteed
         //   within the worker budget share (`json_decode(..., JSON_THROW_ON_ERROR)`
         //   rejects invalid JSON cleanly with the same `[]` result, H-HSC-36).
         $cached = self::$ValidatedJson !== null ? (self::$ValidatedJson[$this] ?? null) : null;
         if ($cached !== null && $cached[0] === $input) {
            if ($cached[1] === false) {
               return [];
            }
         }
         else {
            $share = intdiv(Server::$maxWorkerPendingBytes, 2);
            if (
               ($share < 4_194_304 || strlen($input) > intdiv($share - 2_097_152, 200))
               && json_validate($input) === false
            ) {
               return [];
            }
         }

         try {
            $decoded = json_decode(
               json: $input,
               associative: true,
               depth: 512,
               flags: JSON_THROW_ON_ERROR
            );
            /** @var array<string> $inputs */
            $inputs = is_array($decoded) ? $decoded : [];
            return $inputs;
         }
         catch (JsonException) {
            return [];
         }
      }

      // @ application/x-www-form-urlencoded — the only media-type where
      //   parse_str() is a valid parser for the body.
      if (
         $contentType !== ''
         && stripos($contentType, 'application/x-www-form-urlencoded') !== false
      ) {
         /** @var array<string> $inputs */
         $inputs = [];
         parse_str(string: $input, result: $inputs);
         return $inputs; // @phpstan-ignore return.type
      }

      // @ Unknown / missing Content-Type — refuse to guess.
      return [];
   }
   /**
    * Download the request body data (files and fields).
    *
    * @return array<array<string>>|null The request method.
    */
   /**
    * @return array<string, mixed>|null
    */
   public function download (null|string $key = null): array|null
   {
      if ($this->Body->streaming && $this->Body->streamed) {
         throw new LogicException(
            'Cannot call Request::download() on a streamed HTTP/2 request; use $Request->Body->read() inside Response::defer().'
         );
      }

      // : parsed files || null
      if ($key === null) {
         /** @var array<string,array<string,bool|int|string|array<int|string,bool|int|string>>> $files */
         $files = $this->_files;

         return $files;
      }

      if ( isSet($this->_files[$key]) ) {
         /** @var array<string,bool|int|string|array<int|string,bool|int|string>> $file */
         $file = $this->_files[$key];
         return $file;
      }

      return null;
   }
   /**
    * Persist an uploaded file into a Storage disk, then drop its temp file.
    *
    * Opens the part's temp file as a readable stream and streams it into `$Disk`
    * (Local stream-copy / S3 multipart — constant memory). On success the temp
    * file is removed and its cross-worker reservation released, so `clean()` has
    * nothing left to do for this part. The failure reason (on `false`) is on the
    * driver: `$Disk->error`.
    *
    * @param array<string,mixed> $options Driver-specific write options (e.g. S3 `type`, `meta`).
    * @return string|false The stored path on success, false otherwise.
    */
   public function store (string $key, string $path, Driver $Disk, array $options = []): string|false
   {
      // ? Single uploaded file part, decoded without error
      $file = $this->_files[$key] ?? null;
      if (
         is_array($file) === false ||
         isSet($file['tmp_name']) === false ||
         is_string($file['tmp_name']) === false ||
         ($file['error'] ?? 1) !== 0
      ) {
         return false;
      }
      // ? Temp file still on disk
      $tmp = $file['tmp_name'];
      if ($tmp === '' || is_file($tmp) === false) {
         return false;
      }

      // ! Default destination to the uploaded name when omitted / directory-only
      $name = is_string($file['name'] ?? null) ? $file['name'] : 'upload';
      if ($path === '') {
         $path = $name;
      }
      else if (str_ends_with($path, '/') === true) {
         $path .= $name;
      }

      // ! Open the temp file as the upload source
      $source = @fopen($tmp, 'rb');
      if ($source === false) {
         return false;
      }

      // @ Stream the temp file into the disk (Local copy / S3 multipart)
      $stored = $Disk->write($path, $source, $options);
      @fclose($source);
      // ? Keep the temp on failure so clean() still reclaims it
      if ($stored === false) {
         return false;
      }

      // @ Consume the temp: remove it + release its aggregate-cap reservation,
      //   then blank tmp_name so a later clean() skips this (now-persisted) part
      if ($this->remove($tmp)) {
         $this->_files[$key]['tmp_name'] = '';
      }

      // :
      return $path;
   }
   /**
    * Receive the request body data.
    *
    * @return array<array<string>>|string|null The request method.
    */
   /**
    * @return array<string, mixed>|string|null
    */
   public function receive (null|string $key = null): array|string|null
   {
      if ($this->Body->streaming && $this->Body->streamed) {
         throw new LogicException(
            'Cannot call Request::receive() on a streamed HTTP/2 request; use $Request->Body->read() inside Response::defer().'
         );
      }

      // @ Materialize Body->input from Body->raw without running `Body::parse()`'s
      //   discarded `json_validate()` scan (H-HSC-36).
      //   Side-effect: $this->input property hook stops recursing once
      //   $Body->input is non-null.
      if ($this->Header->get('Content-Type') !== null) {
         if ($this->Body->downloaded < $this->Body->length) {
            $this->Body->waiting = true;
         }
         else {
            $this->Body->waiting = false;
            $this->Body->input = $this->Body->raw;
         }
      }
      // ? Guarantee materialization: raw body is the input for unparsed media types.
      $this->Body->input ??= $this->Body->raw;

      // @ Pure parser: returns parsed body as array (or [] for unknown CT).
      //   Stored on the Request to back $fields without populating $_POST.
      // ? Never re-parse a streaming body: `Decoder_Downloading` publishes its
      //   parts through `fields`/`files` and writes no `raw`, so the input
      //   materialized above is empty by construction and `input()` would
      //   answer `[]` — not `null` — over the decoder's map. Same invariant the
      //   `$fields` hook carries; this path simply did not honor it.
      $parsed = $this->Body->streaming ? null : $this->input();
      if ($parsed !== null) {
         // ? A deferred snapshot pays for what it parses (`capture()`) — the
         //   growth only: a later call parses the same body again
         if ($this->Bodies !== null) {
            $this->charge(Buffers::tally($parsed) - Buffers::tally($this->_fields));
         }
         $this->_fields = $parsed;
      }

      // : parsed fields || null
      if ($key === null) {
         return $this->_fields;
      }

      if (isSet($this->_fields[$key])) {
         $value = $this->_fields[$key];

         if (is_array($value)) {
            /** @var array<string,mixed> $value */
            return $value;
         }

         return (string) $value;
      }

      return null;
   }

   // HTTP Authentication
   /**
    * Parse supported HTTP `Authorization` credentials.
    *
    * Supports Basic credentials only. Bearer tokens are exposed through the
    * `$token` property and verified by router authentication guards.
    *
    * @return Basic|null
    */
   public function authenticate (): Basic|null
   {
      if ($this->authParsed) {
         return $this->AuthCredentials;
      }

      $this->authParsed = true;

      $authorization = $this->Header->get('Authorization');

      if (! is_string($authorization)) {
         return null;
      }

      // ? Basic credentials.
      if (stripos($authorization, 'Basic ') === 0) {
         $encoded_credentials = trim(substr($authorization, 6));
         if ($encoded_credentials === '') {
            return null;
         }

         $decoded_credentials = base64_decode($encoded_credentials, true);
         if ($decoded_credentials === false) {
            return null;
         }

         if (strpos($decoded_credentials, ':') === false) {
            return null;
         }

         [$username, $password] = explode(':', $decoded_credentials, 2);
         // ? A deferred snapshot pays for what it parses (`capture()`); a
         //   refused parse leaves the credentials unparsed, as before it
         if ($this->Bodies !== null) {
            try {
               $this->charge(Buffers::weigh(strlen($username)) + Buffers::weigh(strlen($password)) + self::CREDENTIALS);
            }
            catch (Refusal $Refusal) {
               $this->authParsed = false;

               throw $Refusal;
            }
         }

         $this->username = $username;
         $this->password = $password;

         $this->AuthCredentials = new Basic($username, $password);
         return $this->AuthCredentials;
      }

      return null;
   }

   // HTTP Content Negotiation
   public const int ACCEPTS_TYPES = 1;
   public const int ACCEPTS_LANGUAGES = 2;
   public const int ACCEPTS_CHARSETS = 4;
   public const int ACCEPTS_ENCODINGS = 8;
   /**
    * Negotiate the request content.
    *
    * @param int $with The content to negotiate.
    *
    * @return array<string> The negotiated content.
    */
   public function negotiate (int $with = self::ACCEPTS_TYPES): array
   {
      switch ($with) {
         case self::ACCEPTS_TYPES:
            // @ Accept
            $header = $this->Header->get('Accept');
            $pattern = '/([\w\/\+\*.-]+)(?:;\s*q\s*=\s*(\d*(?:\.\d+)?))?/i';

            break;
         case self::ACCEPTS_CHARSETS:
            // @ Accept-Charset
            $header = $this->Header->get('Accept-Charset');
            $pattern = '/([a-z0-9]{1,8}(?:[-_][a-z0-9]{1,8}){0,3})\s*(?:;\s*q\s*=\s*(\d*(?:\.\d+)?))?/i';

            break;
         case self::ACCEPTS_LANGUAGES:
            // @ Accept-Language
            // ! Subtag + quality groups MUST be non-capturing/aligned so the
            //   quality lands in $match[2] like the other headers — with the
            //   old capturing subtag, `pt-BR` got quality (float) '-BR' = 0.0
            //   and sorted last (or was dropped by the q=0 filter below).
            // ! RFC 4647 language-range grammar: `*` wildcard and up to 16
            //   captured alphanumeric subtags (matching `Locales::MAX_SUBTAGS`);
            //   any `> 16`-subtag tail is still consumed non-capturing so the
            //   trailing `;q=...` never detaches into phantom tokens, and tags
            //   with an excess `-subtag` suffix are skipped rather than silently
            //   truncated into shorter prefixes (H-LANG-1).
            $header = $this->Header->get('Accept-Language');
            $pattern = '/(?|(\*)|([a-z]{1,8}(?:-[a-z0-9]{1,8}){0,15}+)(?:-[a-z0-9]{1,8})*+)\s*(?:;\s*q\s*=\s*(\d*(?:\.\d+)?))?/i';

            // ! Per-parse reset — a headerless (or all-accepting) request
            //   must not inherit the previous parse's refusals; a snapshot
            //   pays only for growth over them
            $excluded = $this->exclusions;
            $this->exclusions = [];

            break;
         case self::ACCEPTS_ENCODINGS:
            // @ Accept-Encoding
            $header = $this->Header->get('Accept-Encoding');
            $pattern = '/([a-z0-9]{1,8}(?:[-_][a-z0-9]{1,8}){0,3})\s*(?:;\s*q\s*=\s*(\d*(?:\.\d+)?))?/i';

            break;
         default:
            $header = null;
            $pattern = null;
            break;
      }

      // @ Validate header
      if ( empty($header) ) {
         return [];
      }

      if ($pattern === null) {
         return [];
      }

      // @ Scan bounded entries (H-HSC-17, CVE-2020-27223)
      $results = [];
      $refused = [];
      $offset = 0;
      $length = strlen($header);
      $parsed = 0;
      while ($parsed < self::MAX_NEGOTIATE && $offset < $length) {
         if (preg_match($pattern, $header, $match, PREG_OFFSET_CAPTURE, $offset) !== 1) {
            break;
         }

         $offset = $match[0][1] + strlen($match[0][0]);
         $parsed++;
         $item = $match[1][0];
         // ? Drop > 16-subtag language ranges instead of truncating them into
         //   a shorter prefix (avoids broadening `;q=0` exclusions).
         if (
            $with === self::ACCEPTS_LANGUAGES
            && $item !== '*'
            && ($header[$match[1][1] + strlen($item)] ?? '') === '-'
         ) {
            continue;
         }
         $quality = (float) ($match[2][0] ?? 1.0);

         // ? RFC 9110: q=0 means "not acceptable" — refused items are kept
         //   apart instead of silently dropped, so language negotiation can
         //   still honor the exclusion through wildcard/expansion matching.
         //   Duplicate ranges with different qualities: the last one wins.
         if ($quality <= 0.0) {
            unset($results[$item]);
            $refused[$item] = true;

            continue;
         }
         unset($refused[$item]);

         // ? RFC 9110 §12.4.2: quality ranges 0..1 — clamp invalid excess
         if ($quality > 1.0) {
            $quality = 1.0;
         }

         $results[$item] = $quality;
      }

      // ! Exclusions surface only for Accept-Language — the other Accept-*
      //   negotiations keep their accepted-only contract
      if ($with === self::ACCEPTS_LANGUAGES && $refused !== []) {
         $exclusions = array_keys($refused);
         // ? A deferred snapshot pays for what it parses (`capture()`) — the
         //   growth only: a later read rebuilds the same list
         if ($this->Bodies !== null) {
            try {
               $this->charge(Buffers::tally($exclusions) - Buffers::tally($excluded ?? []));
            }
            catch (Refusal $Refusal) {
               // ! A refused parse keeps the refusals parsed before it
               $this->exclusions = $excluded ?? [];

               throw $Refusal;
            }
         }
         $this->exclusions = $exclusions;
      }

      uasort($results, function ($a, $b) {
         return $b <=> $a;
      });

      return array_keys($results);
   }

   // HTTP Caching Specification
   public function freshen (): bool
   {
      if ($this->method !== 'GET' && $this->method !== 'HEAD') {
         return false;
      }

      $if_modified_since = $this->Header->get('If-Modified-Since');
      $if_none_match = $this->Header->get('If-None-Match');
      if ( ! $if_modified_since && ! $if_none_match ) {
         return false;
      }

      // @ cache-control
      $cache_control = $this->Header->get('Cache-Control');
      if ($cache_control && preg_match('/(?:^|,)\s*?no-cache\s*?(?:,|$)/', $cache_control)) {
         return false;
      }

      // @ if-none-match
      if ($if_none_match && $if_none_match !== '*') {
         $entity_tag = WPI->Response->Header->get('ETag');

         if ( ! $entity_tag ) {
            return false;
         }

         $entity_tag_stale = true;

         // ? HTTP Parse Token List
         $matches = [];
         $start = 0;
         $end = 0;
         // @ Gather tokens
         for ($i = 0; $i < strlen($if_none_match); $i++) {
            switch ($if_none_match[$i]) {
               case ' ':
                  if ($start === $end) {
                     $start = $end = $i + 1;
                  }
                  break;
               case ',':
                  $matches[] = substr($if_none_match, $start, $end);
                  $start = $end = $i + 1;
                  break;
               default:
                  $end = $i + 1;
                  break;
            }
         }
         // final token
         $matches[] = substr($if_none_match, $start, $end);

         for ($i = 0; $i < count($matches); $i++) {
            $match = $matches[$i];
            if ($match === $entity_tag || $match === 'W/' . $entity_tag || 'W/' . $match === $entity_tag) {
               $entity_tag_stale = false;
               break;
            }
         }

         if ($entity_tag_stale) {
            return false;
         }
      }

      // @ if-modified-since
      if ($if_modified_since !== null) {
         $last_modified = WPI->Response->Header->get('Last-Modified');
         if ($last_modified === '') {
            return false;
         }

         $last_modified_time = strtotime($last_modified);
         $if_modified_since_time = strtotime($if_modified_since);
         if ($last_modified_time === false || $if_modified_since_time === false) {
            return false;
         }

         $modified_stale = $last_modified_time > $if_modified_since_time;
         if ($modified_stale) {
            return false;
         }
      }

      return true;
   }

   /**
    * Parse range header field
    *
    * @param int $size
    * @param string $header
    * @param bool $combine
    *
    * @return int|array<int|string, array<string, int>|string>
    */
   public function range (int $size, string $header, bool $combine = false): int|array
   {
      // @ Validate
      $equalIndex = strpos($header, '=');
      if ($equalIndex === false) {
         return -2; // @ Return malformed header string
      }

      // @ Split ranges
      $maxRanges = self::$maxRanges;
      if ($maxRanges < 1) {
         return -1; // Unsatisfiable range set
      }

      $headerRanges = explode(',', substr($header, $equalIndex + 1), $maxRanges + 1);
      $rangeCount = count($headerRanges);
      if ($rangeCount > $maxRanges) {
         return -1; // Unsatisfiable range set
      }
      $ranges = [];

      // @ Iterate ranges (0-1,50-100,...)
      for ($i = 0; $i < $rangeCount; $i++) {
         $range = explode('-', trim($headerRanges[$i]), 3);

         if ( count($range) !== 2 ) {
            return -1; // Unsatisfiable range
         }

         $range[0] = trim($range[0]);
         $range[1] = trim($range[1]);

         if ( $range[0] !== '' && ! ctype_digit($range[0]) ) {
            return -1; // Unsatisfiable range
         }
         if ( $range[1] !== '' && ! ctype_digit($range[1]) ) {
            return -1; // Unsatisfiable range
         }

         $start = (int) $range[0];
         $end = (int) $range[1];

         if ($range[0] === '') {
            $start = $size - $end;
            $end = $size - 1;
         }
         else if ($range[1] === '') {
            $end = $size - 1;
         }

         // @ Limit last-byte-pos to current length
         if ($end > $size - 1) {
            $end = $size - 1;
         }

         if ($start > $end || $start < 0) {
            continue;
         }

         $ranges[] = [
            'start' => $start,
            'end' => $end
         ];
      }

      if ( empty($ranges) ) {
         return -1; // Unsatisfiable range
      }

      if ($combine) {
         // @ Combine overlapping & adjacent ranges
         // @ Map with index
         $ordered = array_map(
            function ($range, $index) {
               return [
                  'start' => $range['start'],
                  'end' => $range['end'],
                  'index' => $index
               ];
            },
            $ranges,
            array_keys($ranges)
         );
         // @ Sort by range start
         usort($ordered, function ($a, $b) {
            return (int) $a['start'] - (int) $b['start'];
         });
     
         for ($j = 0, $i = 1; $i < count($ordered); $i++) {
            $next = &$ordered[$i];
            $current = &$ordered[$j];

            if ((int) $next['start'] > (int) $current['end'] + 1) {
               // @ Next range
               $ordered[++$j] = $next;
            }
            else {
               // @ Merge range and retain its earliest request position
               if ($next['end'] > $current['end']) {
                  $current['end'] = $next['end'];
               }
               $current['index'] = min($current['index'], $next['index']);
            }
         }

         // @ Trim ordered array
         $ordered2 = array_slice($ordered, 0, $j + 1);

         // @ Generate combined range
         // @ Sort by range index
         usort($ordered2, function ($a, $b) {
            return (int) $a['index'] - (int) $b['index'];
         });
         // @ Map without index
         $ranges = array_map(
            function ($range) {
               return [
                  'start' => (int) $range['start'],
                  'end' => (int) $range['end']
               ];
            },
            $ordered2
         );
      }

      $ranges['type'] = substr($header, 0, $equalIndex);

      return $ranges;
   }

   /**
    * Best-effort removal for one Request-owned upload.
    *
    * Warning-to-exception handlers must not escape cleanup, and the shared
    * disk counter must continue to cover a path whose deletion failed.
    */
   private function remove (string $path): bool
   {
      $absent = false;
      try {
         $absent = ! is_file($path) || @unlink($path);
      }
      catch (Throwable) {
         try {
            $absent = ! is_file($path);
         }
         catch (Throwable) {}
      }

      if ($absent) {
         try {
            Downloads::discard($path);
         }
         catch (Throwable) {}
      }

      return $absent;
   }

   /**
    * Reclaim every temporary upload path in one decoded file-map branch.
    *
    * @param array<int|string,mixed> $files
    */
   private function purge (array $files): void
   {
      foreach ($files as $key => $value) {
         if ($key === 'tmp_name' && is_string($value) && $value !== '') {
            $this->remove($value);
         }
         else if (is_array($value)) {
            $this->purge($value);
         }
      }
   }

   /**
    * Per-request cleanup of uploaded temp files and retained snapshot ledger.
    *
    * Replaces the previous `__destruct`. Called explicitly by the Encoder
    * finally block when `$this->hasFiles` is true. Skipping the destructor
    * removes a per-Request method frame on every shutdown (was 7.94% of CPU
    * on the static-route hot path, where no files exist).
    *
    * @param bool $release Whether to also release the retained `Bodies`
    *    reservation in `Buffers`. Pass `false` when an evicted Fiber still
    *    retains this snapshot during `Evictions::$grace` so temp upload files
    *    are unlinked immediately while worker memory remains accounted.
    */
   public function clean (bool $release = true): void
   {
      // @ Give back the worker-ledger bytes a deferred snapshot was holding.
      //   Only a Request built by `capture()` ever owns one, so this is a
      //   single null read for every other caller.
      if ($release) {
         $customBody = $this->Body::class !== Body::class;
         if (self::$reboundBound === false || self::$bodyActive || $customBody) {
            $this->Body->detach();
         }
         if ($customBody) {
            $this->Body = new Body;
         }
         $Bodies = $this->Bodies;
         if ($Bodies !== null) {
            $Bodies->release();
            $this->Bodies = null;

            // ! Every strong edge to the token drops — this Request's, the one
            //   `capture()` gave the snapshot's head and the one the head gave
            //   the cookie jar the deferred work built — so the token and its
            //   `Buffers` are freed by refcount here, outside the cycle
            //   collector. That jar goes with it: it refers back to the head,
            //   and the pair would outlive the snapshot as garbage.
            //   - Only the snapshot's own token is revoked: one the head or its
            //     jar came to hold in its place is left untouched.
            //   - Released, the token charges nothing more: a cookie parse after
            //     this point stays free either way, and the destructors remain
            //     the safety net of a snapshot dropped without `clean()`, which
            //     credit nothing twice (`release()` is idempotent).
            //   - Only a snapshot reaches this branch: a live Request (cleaned
            //     for its uploads) never builds its jar here.
            $this->Header->revoke($Bodies);
         }
      }

      if ($this->Cancellation !== null && $this->Cancellation->settled) {
         $this->Cancellation = null;
      }
      if ($this->Exchange !== null && $this->Exchange->finished) {
         $this->Exchange = null;
      }

      // ? No uploads — fast path (callers gate on $this->hasFiles)
      if ($this->_files === []) {
         return;
      }

      // @ Clear cache
      clearstatcache();

      // @ Delete temp files + release aggregate-cap reservations. A warning
      //   promoted by an application error handler must not stop later paths
      //   from being reclaimed, and accounting leaves only with the file.
      try {
         $this->purge($this->_files);
      }
      finally {
         $this->_files = [];
         $this->hasFiles = false;
      }
   }

   /** Mark an installed HTTP/1.1 body decoder eligible for Tier 2(d) reclaim. */
   private static function mark (Packages $Package, Decoder $Decoder, int $bodyBytes = 0): void
   {
      self::$MarkBody ??= Closure::bind(
         static function (Packages $Package, Decoder $Decoder, int $bodyBytes): void {
            $now = time();
            $Package->ReclaimableDecoder = $Decoder;
            $Package->reclaimIdle = false;
            $Package->readAt = $now;
            $Package->readAtNS = (int) hrtime(true);
            $Package->expiredReadBytes = $Package->readBytes;
            $Package->expiredReads = $Package->readCount;
            $Connection = $Package->Peer ?? ($Package instanceof Connection ? $Package : null);
            if (
               $bodyBytes >= Packages::READ_PROGRESS_QUANTUM
               && $Package->lingering === 0
               && $Package->closeAfterDrain === false
               && $Package->rejected === false
               && $Connection !== null
            ) {
               $Connection->used = $now;
            }
         },
         null,
         Packages::class
      );
      (self::$MarkBody)($Package, $Decoder, $bodyBytes);
   }
}
