<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;


use function array_key_first;
use function count;
use function ctype_digit;
use function explode;
use function is_string;
use function strcasecmp;
use function strcspn;
use function stripos;
use function strlen;
use function strncasecmp;
use function strncmp;
use function strpos;
use function strspn;
use function strstr;
use function strtolower;
use function substr;
use function substr_count;
use function trim;
use Closure;
use Error;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Modules\HTTP;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;


/**
 * Centralized HTTP/1.1 framing parser (Recommendation #1).
 *
 * Performs a SINGLE linear scan over the request-head buffer and produces a
 * canonical value object. Replaces the previous combination of:
 *   - ad-hoc `stripos` chains in `Request::decode()` for `Content-Length`,
 *     `Transfer-Encoding`, `Expect`, `Content-Type`, `Connection`, and `Host`;
 *   - a parallel parse in `Request\Raw\Header::build()` that built the
 *     application-facing `$fields` map.
 *
 * One scan, one source of truth: the same loop that decides framing also
 * builds the lowercased `$fields` array consumed by `Header::adopt()`.
 *
 * Rejection contract: on any rejection, `Frame::parse()` calls
 * `$Package->reject()` itself and returns `null`. The caller (`Request::decode()`)
 * just returns `0`. Incomplete buffers also return `null` (without `reject()`)
 * so the caller waits for more bytes.
 *
 * A debug dump masks the credential fields (`HTTP::SECRET_HEADERS`) and the
 * raw header block, which carries them.
 */
final class Frame
{
   use Redactable;


   // * Config
   /**
    * RFC 9110 §5.6.2 tchar set — the complete alphabet of a field-name / token.
    * Used with `strspn()` so validation stays one C-call per field; shared with
    * `Decoder_HTTP2` for method-token parity.
    */
   public const string TCHAR =
      "!#$%&'*+-.^_`|~"
      . '0123456789'
      . 'abcdefghijklmnopqrstuvwxyz'
      . 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

   /**
    * RFC 3986 / RFC 9112 §3.2 URI alphabet allowed unencoded in a
    * request-target (unreserved, sub-delims, `:`, `@`, `/`, `?`, `%`, `[`, `]`).
    * Rejects C0 controls (including HTAB/CR/LF), SP, DEL, `#` (fragment),
    * `\` (backslash) and all non-ASCII octets (`0x80–0xFF`) in one C `strspn()`.
    */
   private const string TARGET_VALID =
      "!$&'()*+,-./0123456789:;=?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[]_abcdefghijklmnopqrstuvwxyz~%";

   private const string CTL =
      "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0A\x0B\x0C\x0D\x0E\x0F"
      . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F"
      . "\x7F";

   /**
    * RFC 3986 host characters (unreserved + sub-delims + pct-encoding), which
    * deliberately EXCLUDE `@`, `[`, `]`, `/` and `:` — a Host field carries
    * `uri-host [ ":" port ]` and never userinfo (audit 2026-07-27 M1).
    */
   private const string HOSTCHAR =
      "!$&'()*+,;=%-._~"
      . '0123456789'
      . 'abcdefghijklmnopqrstuvwxyz'
      . 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
   /**
    * Memory a parsed field value costs a Request beyond its strings: its map
    * bucket and the copies the Request keeps (measured, rounded up).
    */
   private const int FIELD_BYTES = 96;

   // # Request line
   public string $method = '';
   public string $URI = '';
   public string $protocol = '';

   // # Header block
   /** Raw header block, with any test-only `X-Bootgly-Test:` line stripped. */
   #[Secret]
   public string $headerRaw = '';
   /** @var array<string, string|array<int,string>> Lowercase-keyed field map. */
   #[Secret(HTTP::SECRET_HEADERS)]
   public array $fields = [];

   // # Framing decisions
   public null|int $contentLength = null;
   public bool $chunked = false;
   public bool $expectContinue = false;
   public string $contentType = '';
   public string $multipartBoundary = '';
   public string $hostValue = '';
   public bool $closeConnection = false;

   // # Offsets
   public int $separatorPosition = 0;
   public int $length = 0;

   // * Metadata
   //   Reference alias to `Packages::$rebound`, bound once per worker so
   //   `resolve()` skips the virtual `$Connection` getter unless rebound.
   private static bool $rebound = false;
   private static bool $reboundBound = false;
   // # Header-block memo
   /**
    * Per-worker memo of the header-block field scan, keyed on the raw block
    * bytes and stored only after a fully-successful scan. Query-bearing
    * targets bypass the decoder's exact-input cache by design, yet keep-alive
    * traffic repeats a byte-identical header block on every request — the
    * scan is a pure function of those bytes. Request-line and runtime-limit
    * guards always replay per request.
    * @var array<string,array{
    *    0: array<string, string|array<int,string>>,
    *    1: null|int, 2: bool, 3: bool, 4: string, 5: string, 6: bool, 7: bool,
    *    8: int
    * }>
    */
   private static array $scans = [];


   /**
    * Weigh the memory a parsed head costs while a Request keeps it — the
    * raw header block and every field name and value at their allocator
    * footprint (`Buffers::weigh()`), plus `FIELD_BYTES` per field value.
    *
    * An unfinished request body keeps its Request, so its decoder charges
    * this with the body; a deferred snapshot keeps its own copy of the head
    * (`Request::capture()`). Both draw on `Decoders\Bodies::hold()`.
    *
    * @param string $raw The raw header block.
    * @param array<string, string|array<int,string>> $fields The parsed field map.
    */
   public static function weigh (string $raw, array $fields): int
   {
      // !
      $bytes = Buffers::weigh(strlen($raw));

      // @@
      foreach ($fields as $name => $value) {
         $bytes += Buffers::weigh(strlen((string) $name));

         if (is_string($value)) {
            $bytes += Buffers::weigh(strlen($value)) + self::FIELD_BYTES;
            continue;
         }

         foreach ($value as $item) {
            $bytes += Buffers::weigh(strlen($item)) + self::FIELD_BYTES;
         }
      }

      // :
      return $bytes;
   }

   /**
    * Check a Host authority against RFC 9110 §7.2 `uri-host [ ":" port ]`.
    *
    * Public because HTTP/2 carries the same authority through `:authority` on
    * its own decode path: one grammar, not two that can drift.
    * (audit 2026-07-27 M1).
    *
    * `Request::allow()` strips a port by taking the LAST colon, so an authority
    * carrying userinfo — `allowed.example:@evil.example` — reduced to the
    * allowed name and passed the allowlist while `Request::$host` kept the
    * hostile value for the application to interpolate into an absolute URL.
    * Rejecting the grammar here means no such value ever reaches the request,
    * with or without an allowlist configured.
    */
   public static function check (string $value): bool
   {
      // ?: Absence is handled by the mandatory-Host guard, not here.
      if ($value === '') {
         return true;
      }

      $length = strlen($value);

      // # IP-literal
      if ($value[0] === '[') {
         $bracket = strpos($value, ']');
         if ($bracket === false) {
            return false;
         }

         $offset = $bracket + 1;
      }
      // # reg-name / IPv4address
      else {
         // ! The span stops at the FIRST octet outside the host alphabet, so a
         //   second colon or any userinfo marker fails below instead of being
         //   hidden. Offset-based: this runs on every parsed Host field and
         //   allocated three substrings before.
         $offset = strspn($value, self::HOSTCHAR);
         if ($offset === 0) {
            return false;
         }
      }

      // ?: Bare authority — no port part.
      if ($offset === $length) {
         return true;
      }
      if ($value[$offset] !== ':') {
         return false;
      }

      // ?: `host:` with no digits is malformed; a port is 1*DIGIT.
      $port = $offset + 1;
      return $port < $length && strspn($value, '0123456789', $port) === $length - $port;
   }

   /**
    * Pick the RFC status line for a request head that exceeded the 16 KiB cap.
    *
    * Runs exclusively on the two rejection branches (never on valid heads),
    * keeping the status independent of TCP packet boundaries:
    *   - method longer than any implemented verb (> 7 bytes): 501 (or 400 if
    *     not a valid token);
    *   - unclosed request line within 16 KiB or request-target > 8192 bytes: 414;
    *   - complete request line within bounds (oversized/excessive headers): 431.
    */
   private static function reject (string $buffer, int $size): string
   {
      $limit = $size < 16384 ? $size : 16384;
      $lineEnd = strpos($buffer, "\r\n");

      // ? Request line itself did not close within 16 KiB
      if ($lineEnd === false || $lineEnd >= $limit) {
         $space = strpos($buffer, ' ');
         if ($space === 0) {
            return "HTTP/1.1 400 Bad Request\r\n\r\n";
         }
         // ? No SP yet, or method token longer than longest implemented verb (7 bytes)
         if ($space === false || $space > 7) {
            $sampleLen = $space === false ? $limit : $space;
            if (strspn($buffer, self::TCHAR, 0, $sampleLen) !== $sampleLen) {
               return "HTTP/1.1 400 Bad Request\r\n\r\n";
            }
            return "HTTP/1.1 501 Not Implemented\r\n\r\n";
         }

         return "HTTP/1.1 414 URI Too Long\r\n\r\n";
      }

      // @ Request line closed within 16 KiB: inspect method and target lengths
      $meta = substr($buffer, 0, $lineEnd);
      $parts = explode(' ', $meta, 3);
      $method = $parts[0];
      $URI = $parts[1] ?? '';
      if ($method === '') {
         return "HTTP/1.1 400 Bad Request\r\n\r\n";
      }
      if (strlen($method) > 7) {
         if (strspn($method, self::TCHAR) !== strlen($method)) {
            return "HTTP/1.1 400 Bad Request\r\n\r\n";
         }
         return "HTTP/1.1 501 Not Implemented\r\n\r\n";
      }
      if (strlen($URI) > 8192) {
         return "HTTP/1.1 414 URI Too Long\r\n\r\n";
      }

      return "HTTP/1.1 431 Request Header Fields Too Large\r\n\r\n";
   }

   /**
    * Parse a non-exact `Transfer-Encoding` header value as a comma-separated
    * list (RFC 9110 §5.6.1.2 / RFC 9112 §6.1, §6.3).
    *
    * Kept out of `parse()` so the hot path keeps a minimal frame footprint.
    *
    * @return int 0 = valid single `chunked`, 400 = malformed/non-final,
    *             501 = unsupported coding preceding a final `chunked`.
    */
   private static function classify (string $value): int
   {
      $codings = [];
      $emptyElements = 0;

      foreach (explode(',', $value) as $element) {
         $item = trim($element, " \t");
         if ($item === '') {
            if (++$emptyElements > 16) {
               return 400;
            }
            continue;
         }
         $codings[] = $item;
      }

      $codingCount = count($codings);
      // ? Empty list or final coding is not exactly `chunked` (no parameters,
      //   per RFC 9112 §6.3 item 4 / §7.1) → 400.
      if (
         $codingCount === 0
         || strcasecmp($codings[$codingCount - 1], 'chunked') !== 0
      ) {
         return 400;
      }
      // ? Single `chunked` after dropping empty list elements (`, chunked`, `chunked,`).
      if ($codingCount === 1) {
         return 0;
      }
      // ? Multiple codings ending in `chunked`: repeated `chunked` or malformed
      //   token → 400; otherwise unsupported coding before `chunked` → 501.
      for ($i = 0; $i < $codingCount - 1; $i++) {
         $prior = $codings[$i];
         if (
            strcasecmp($prior, 'chunked') === 0
            || strspn($prior, self::TCHAR) !== strlen($prior)
         ) {
            return 400;
         }
      }

      return 501;
   }

   /**
    * Validate (and optionally apply onto `$Frame`) an `absolute-form`
    * request-target (RFC 9112 §3.2.2).
    *
    * Accepts only case-insensitive `http://` (over cleartext) or `https://`
    * (over TLS), requires a non-empty authority without userinfo that passes
    * `self::check()`, and normalizes an empty path to `/`.
    */
   private static function resolve (Packages $Package, string $URI, null|self $Frame = null): bool
   {
      if (strncasecmp($URI, 'http://', 7) === 0) {
         $schemeLen = 7;
         $isHttps = false;
      }
      else if (strncasecmp($URI, 'https://', 8) === 0) {
         $schemeLen = 8;
         $isHttps = true;
      }
      else {
         return false;
      }

      // ? Transport scheme parity (RFC 9110 §7.4): `https://` only over TLS,
      //   `http://` only over cleartext.
      if (self::$reboundBound === false) {
         self::$reboundBound = true;
         $Ref = Closure::bind(
            static function & (): bool {
               return Packages::$rebound;
            },
            null,
            Packages::class
         );
         self::$rebound = &$Ref();
      }
      if (self::$rebound === false && $Package instanceof Connection) {
         $encrypted = $Package->encrypted;
      }
      else {
         try {
            $encrypted = $Package->Connection->encrypted;
         }
         catch (Error) {
            $encrypted = false;
         }
      }
      if ($isHttps !== $encrypted) {
         return false;
      }

      // @ Split authority from path/query at the first `/` or `?`
      $rest = substr($URI, $schemeLen);
      $split = strcspn($rest, '/?');
      $authority = substr($rest, 0, $split);
      if ($authority === '' || self::check($authority) === false) {
         return false;
      }

      if ($Frame !== null) {
         $tail = substr($rest, $split);
         if ($tail === '') {
            $normalized = '/';
         }
         else if ($tail[0] === '?') {
            $normalized = "/{$tail}";
         }
         else {
            $normalized = $tail;
         }

         $Frame->URI = $normalized;
         $Frame->hostValue = $authority;
         $Frame->fields['host'] = $authority;
      }

      return true;
   }

   /**
    * Parse the request head out of `$buffer`.
    *
    * @return self|null `null` when the head is incomplete (caller waits for
    *   more bytes) OR when the request was rejected (`$Package->reject()`
    *   has already been invoked). Both cases must result in the caller
    *   returning `0` from `Request::decode()`.
    */
   public static function parse (Packages $Package, string &$buffer, int $size): null|self
   {
      // @ Locate the head/body separator.
      $separator_position = strpos($buffer, "\r\n\r\n");
      if ($separator_position === false) {
         if ($size >= 16384) {
            $Package->reject(self::reject($buffer, $size));
         }
         return null;
      }

      // ? The same cap once the separator IS present (audit N2). Checking it
      //   only while the head looked incomplete made the limit depend on
      //   packetization: a complete oversized head delivered in one transport
      //   read skipped it entirely.
      if ($separator_position + 4 > 16384) {
         $Package->reject(self::reject($buffer, $size));
         return null;
      }

      // @ Reject bare-LF in the head (a `\n` not preceded by `\r`), BEFORE the
      //   request line is parsed. The head is split on CRLF only, so a lone LF
      //   lets a tolerant upstream proxy and Bootgly disagree on line
      //   boundaries (request smuggling) and can fold a pseudo-header into the
      //   request-line `protocol` token. A CRLF-terminated head has exactly as
      //   many LFs as CRLFs; any surplus LF is bare. Bare CRs are already
      //   rejected downstream at zero extra scan cost: in the request line by
      //   `TARGET_CTL` / the protocol check / method `TCHAR`, and in header
      //   lines by `TCHAR` / `CTL` (which contains `\x0D`) / colon check.
      $head_length = $separator_position + 4;
      if (
         substr_count($buffer, "\n", 0, $head_length)
         !== substr_count($buffer, "\r\n", 0, $head_length)
      ) {
         $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
         return null;
      }

      // @ Request line (first line of the head).
      $meta_raw = strstr($buffer, "\r\n", true);
      if ($meta_raw === false) {
         $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
         return null;
      }
      @[$method, $URI, $protocol] = explode(' ', $meta_raw, 3);
      if (! $method || ! $URI || ! $protocol) {
         $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
         return null;
      }
      // @ Validate the request-line protocol token, BEFORE any framing
      //   decision. It is otherwise consumed only via exact equality
      //   (`=== 'HTTP/1.1'` / `=== 'HTTP/1.0'`), so an unconstrained version
      //   (`HTTP/9.9`, `HTTP/1.1x`, ` HTTP/1.1`) silently turns off both the
      //   mandatory-Host guard and the Host allowlist. Hot path is `HTTP/1.1`
      //   → first compare short-circuits, second is skipped.
      if ($protocol !== 'HTTP/1.1' && $protocol !== 'HTTP/1.0') {
         // ? RFC 9112 §2.3: HTTP-version = "HTTP/" DIGIT "." DIGIT (case-sensitive).
         //   Only a syntactically valid unsupported version gets 505; malformed
         //   version tokens, extra spaces in request-target, and trailing SP get 400.
         if (
            strlen($protocol) === 8
            && strncmp($protocol, 'HTTP/', 5) === 0
            && ctype_digit($protocol[5])
            && $protocol[6] === '.'
            && ctype_digit($protocol[7])
         ) {
            $Package->reject("HTTP/1.1 505 HTTP Version Not Supported\r\n\r\n");
            return null;
         }

         $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
         return null;
      }
      switch ($method) {
         case 'GET':
         case 'HEAD':
         case 'POST':
         case 'PUT':
         case 'PATCH':
         case 'DELETE':
         case 'OPTIONS':
            break;
         case 'TRACE':
         case 'CONNECT':
            $Package->reject("HTTP/1.1 501 Not Implemented\r\n\r\n");
            return null;
         default:
            // ? RFC 9110 §9.1: malformed method tokens get 400; unrecognized
            //   valid method tokens get 501 Not Implemented (405 stays the
            //   router's answer for a known method disallowed on a resource).
            if (strspn($method, self::TCHAR) !== strlen($method)) {
               $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
               return null;
            }
            $Package->reject("HTTP/1.1 501 Not Implemented\r\n\r\n");
            return null;
      }
      if (strlen($URI) > 8192) {
         $Package->reject("HTTP/1.1 414 URI Too Long\r\n\r\n");
         return null;
      }
      // ? RFC 9112 §3.2 / RFC 3986: request-target octets must stay within the
      //   URI alphabet (rejects C0/DEL, SP, `#`, `\` and raw non-ASCII bytes
      //   such as UTF-8 / overlong UTF-8 in one C `strspn()` over <= 8 KiB).
      if (strspn($URI, self::TARGET_VALID) !== strlen($URI)) {
         $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
         return null;
      }
      // ? RFC 9112 §3.2 request-target form: origin-form (`/...`) is the hot
      //   path (1 byte compare); asterisk-form (`*`) is valid ONLY with OPTIONS;
      //   absolute-form (`http(s)://...`) is validated here and normalized after
      //   the header-block memo lookup so origin-form carries zero extra state.
      if ($URI[0] !== '/') {
         if ($URI !== '*' || $method !== 'OPTIONS') {
            if (self::resolve($Package, $URI) === false) {
               $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
               return null;
            }
         }
      }

      $meta_length = strlen($meta_raw);
      $header_raw = substr(
         $buffer,
         $meta_length + 2,
         $separator_position - $meta_length
      );

      // @ Strip the test-only `X-Bootgly-Test:` line BEFORE the field scan
      //   so neither `$Request->raw` nor `$Request->headers` surface it. The
      //   value is parked on the Encoder_Testing dispatch path via SAPI.
      if (Server::$Environment === Environments::Test) {
         $xbStart = stripos($header_raw, "\r\nX-Bootgly-Test:");
         if ($xbStart === false && stripos($header_raw, "X-Bootgly-Test:") === 0) {
            $xbLineEnd = strpos($header_raw, "\r\n");
            if ($xbLineEnd !== false) {
               $value = trim(substr($header_raw, 15, $xbLineEnd - 15));
               Server::$testIndexHeader = ctype_digit($value) ? (int) $value : null;
               $header_raw = substr($header_raw, $xbLineEnd + 2);
            }
         }
         else if ($xbStart !== false) {
            $xbLineEnd = strpos($header_raw, "\r\n", $xbStart + 2);
            if ($xbLineEnd !== false) {
               $value = trim(substr(
                  $header_raw, $xbStart + 17, $xbLineEnd - $xbStart - 17
               ));
               Server::$testIndexHeader = ctype_digit($value) ? (int) $value : null;
               $header_raw = substr($header_raw, 0, $xbStart)
                  . substr($header_raw, $xbLineEnd);
            }
         }
      }

      // ? Header-block memo hit — reuse the outputs of an earlier successful
      //   scan of these exact bytes. The Test environment is excluded so the
      //   evidence/testing dispatch path stays untouched.
      $testing = Server::$Environment === Environments::Test;
      $scan = $testing ? null : (self::$scans[$header_raw] ?? null);
      // ! The field lines: replayed with the scan, or the split the scan
      //   walks (`$header_raw` ends each field line with CRLF, so the split
      //   ends with one empty part)
      $parts = $scan === null ? explode("\r\n", $header_raw) : [];
      $lines = $scan === null ? count($parts) - 1 : $scan[8];
      // ? RFC 6585 §5: too many field lines. Every parsed field costs a Request
      //   far more than its bytes, so the count is bounded like the bytes are
      //   — before the scan, and on a scan-memo hit too, so a stored scan
      //   never replays past a lowered cap. (A decode template — at most
      //   `Decoder_::MEMOIZED` lines — is replayed without parsing: the cap
      //   is boot configuration.)
      if ($lines > Request::$maxHeaderFields) {
         $Package->reject("HTTP/1.1 431 Request Header Fields Too Large\r\n\r\n");
         return null;
      }

      if ($scan !== null) {
         [$fields, $contentLength, $chunked, $expectContinue, $contentType,
            $hostValue, $closeConnection, $keepAliveSeen] = $scan;
      }
      else {
      // @ Single linear scan over the header block.
      //   Produces simultaneously: the application `$fields` map (lowercased
      //   keys) and every framing decision needed by `Request::decode()`.
      $fields = [];
      $contentLength = null;
      $contentLengthSeen = false;
      $chunked = false;
      $transferEncodingSeen = false;
      $transferEncodingError = 0;
      $expectContinue = false;
      $contentType = '';
      $hostCount = 0;
      $hostValue = '';
      $closeConnection = false;
      $keepAliveSeen = false;

      foreach ($parts as $line) {
         if ($line === '') {
            continue;
         }

         // @ RFC 9110 §5.5: field-line = field-name ":" OWS field-value OWS.
         //   A SP after ':' is optional (`Content-Length:10` is valid), but
         //   whitespace before ':' is not. Parse at the first colon so
         //   framing and application lookup cannot silently diverge.
         $sepPos = strpos($line, ':');
         // ? A nonempty head line without a colon is not a field line. It used
         //   to be skipped silently, which let an obs-fold or a disguised
         //   duplicate of a framing header sit in the head unseen while a
         //   tolerant upstream still read it (audit N1).
         if ($sepPos === false) {
            $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
            return null;
         }
         $rawKey = substr($line, 0, $sepPos);
         // ? RFC 9110 §5.1: field-name = token = 1*tchar. Previously only
         //   empty/SP/HTAB names were rejected, so `Content-Length\x0B`,
         //   `Transfer-Encoding\x00` and `Bad(Name)` were accepted and then
         //   ignored by framing — exactly the shape a differential proxy
         //   normalizes back into a framing header. One `strspn` C-call per
         //   field keeps this off the profile.
         if ($rawKey === '' || strspn($rawKey, self::TCHAR) !== strlen($rawKey)) {
            $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
            return null;
         }
         $rawValue = trim(substr($line, $sepPos + 1), " \t");
         // ? RFC 9110 §5.5 field-value: HTAB and printable octets only. CR/LF
         //   are already excluded by the line split, but NUL, VT and the rest
         //   of the C0 range reached the application and the logs verbatim.
         if (strcspn($rawValue, self::CTL) !== strlen($rawValue)) {
            $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
            return null;
         }
         $key = strtolower($rawKey);

         // # fields map (RFC 9110 §5.1: case-insensitive).
         if ( isSet($fields[$key]) ) {
            if ( is_string($fields[$key]) ) {
               $fields[$key] = [$fields[$key]];
            }
            $fields[$key][] = $rawValue;
         }
         else {
            $fields[$key] = $rawValue;
         }

         // # Framing-relevant headers (RFC 9112 §6.1, §6.3, RFC 9110 §10.1.1).
         switch ($key) {
            case 'content-length':
               // Reject duplicates (smuggling guard).
               if ($contentLengthSeen) {
                  $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
                  return null;
               }
               $contentLengthSeen = true;
               $clValue = trim($rawValue, " \t");
               if (
                  $clValue === ''
                  || strlen($clValue) > 19
                  || ! ctype_digit($clValue)
               ) {
                  $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
                  return null;
               }
               $contentLength = (int) $clValue;
               break;

            case 'transfer-encoding':
               // ! HTTP/1.0 has no Transfer-Encoding request framing. Reject
               //   every coding as faulty before coding-specific status
               //   selection. The post-scan guard below repeats this invariant
               //   when an HTTP/1.1 block is replayed from the header memo.
               if ($protocol === 'HTTP/1.0') {
                  $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
                  return null;
               }
               // Reject duplicates (smuggling guard).
               if ($transferEncodingSeen) {
                  $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
                  return null;
               }
               $transferEncodingSeen = true;
               // ? Fast path: exact `chunked` (zero list/explode overhead;
               //   `$rawValue` is already OWS-trimmed above).
               if (strcasecmp($rawValue, 'chunked') === 0) {
                  $chunked = true;
                  break;
               }
               $teStatus = self::classify($rawValue);
               if ($teStatus === 400) {
                  $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
                  return null;
               }
               if ($teStatus === 0) {
                  $chunked = true;
                  break;
               }
               // ? Unsupported coding before final `chunked` (`gzip, chunked`):
               //   defer 501 until after the scan so obs-fold or TE+CL wins 400.
               $transferEncodingError = 501;
               break;

            case 'expect':
               $exValue = trim($rawValue, " \t");
               if (strcasecmp($exValue, '100-continue') !== 0) {
                  $Package->reject("HTTP/1.1 417 Expectation Failed\r\n\r\n");
                  return null;
               }
               $expectContinue = true;
               break;

            case 'content-type':
               $contentType = trim($rawValue, " \t");
               break;

            case 'host':
               $hostCount++;
               if ($hostCount > 1) {
                  $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
                  return null;
               }
               $hostValue = trim($rawValue, " \t");
               // ? Reject userinfo and malformed ports before the value can
               //   reach `Request::$host` or the allowlist (audit M1).
               if (self::check($hostValue) === false) {
                  $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
                  return null;
               }
               break;

            case 'connection':
               $cValue = trim($rawValue, " \t");
               if (strcasecmp($cValue, 'close') === 0) {
                  $closeConnection = true;
               }
               else if (strcasecmp($cValue, 'keep-alive') === 0) {
                  $keepAliveSeen = true;
               }
               break;
         }
      }

      // ? Deferred Transfer-Encoding error (e.g. `gzip, chunked`): evaluated
      //   only after the full header scan, so a later malformed line (obs-fold)
      //   or TE+CL conflict always answers 400 and never gets stored in `$scans`.
      if ($transferEncodingError !== 0) {
         if ($contentLength !== null) {
            $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
            return null;
         }
         $Package->reject("HTTP/1.1 501 Not Implemented\r\n\r\n");
         return null;
      }

      // : Memoize only a fully-successful scan (every reject returned above),
      //   bounded against attacker-driven churn: small blocks only, FIFO
      //   eviction at capacity.
      //
      //   Only blocks whose every field name is memoizable are stored (audit
      //   2026-07-27 L4). The memo is keyed on the RAW block, so a credential
      //   line would sit in worker memory in plaintext as the KEY itself —
      //   scrubbing the stored value array could not help. A denylist of
      //   credential-shaped names is not a boundary either: an application can
      //   authenticate with any name it likes. So the allowlist decides, and a
      //   block carrying anything unrecognized is simply never stored — which
      //   costs nothing, because such a block is near-unique per user and was
      //   never the byte-identical repeat the memo exists for.
      $memoizable = $testing === false
         && strlen($header_raw) <= 2048
         && $lines <= Decoder_::MEMOIZED;
      if ($memoizable) {
         foreach ($fields as $name => $ignored) {
            if (isSet(Decoder_::MEMOIZABLE[$name]) === false) {
               $memoizable = false;
               break;
            }
         }
      }

      if ($memoizable) {
         if (count(self::$scans) >= 512) {
            unset(self::$scans[array_key_first(self::$scans)]);
         }
         self::$scans[$header_raw] = [$fields, $contentLength, $chunked,
            $expectContinue, $contentType, $hostValue, $closeConnection,
            $keepAliveSeen, $lines];
      }
      }

      // ! Repeat the HTTP/1.0 Transfer-Encoding guard after the header memo
      //   lookup. The memo key excludes the request line, so HTTP/1.1 can warm
      //   a valid coding block later presented with HTTP/1.0 (audit M1).
      if (
         isSet($fields['transfer-encoding'])
         && $protocol === 'HTTP/1.0'
      ) {
         $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
         return null;
      }

      // ! RFC 9110 §10.1.1 / §15.2: a server MUST NOT send 1xx responses to an
      //   HTTP/1.0 client and MUST ignore a 100-continue expectation in an
      //   HTTP/1.0 request. Checked after the header-block memo lookup: `expect`
      //   is memoizable and the key excludes the request line, so an HTTP/1.1
      //   request can warm the block before an HTTP/1.0 request replays it.
      if ($expectContinue && $protocol === 'HTTP/1.0') {
         $expectContinue = false;
      }

      // @ TE+CL conflict (RFC 9112 §6.1 — must be rejected).
      if ($chunked && $contentLength !== null) {
         $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
         return null;
      }

      // @ Expect: 100-continue interlocks (audit finding #9).
      if ($expectContinue) {
         // Refuse Expect + chunked: app has no chance to veto the body.
         if ($chunked) {
            $Package->reject("HTTP/1.1 417 Expectation Failed\r\n\r\n");
            return null;
         }
         // Refuse Expect + oversized CL up front (no 100→413 sequence).
         if ($contentLength !== null && $contentLength > Request::$maxFileSize) {
            $Package->reject("HTTP/1.1 413 Request Entity Too Large\r\n\r\n");
            return null;
         }
      }

      // @ Host header validation (RFC 9112 §3.2 — required for HTTP/1.1).
      if ($protocol === 'HTTP/1.1' && $hostValue === '') {
         $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
         return null;
      }

      // @ Multipart detection (any body framing) + body-size cap (only when
      //   CL is set: a chunked body is capped as it is de-chunked).
      $multipartBoundary = '';
      if ($contentLength !== null || $chunked) {
         $isMultipart = $contentType !== ''
            && stripos($contentType, 'multipart/form-data') === 0;

         if ($isMultipart) {
            $boundary = self::delimit($contentType);
            if ($boundary === '') {
               $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
               return null;
            }
            $multipartBoundary = $boundary;
         }

         $maxSize = $isMultipart
            ? Request::$maxFileSize
            : Request::$maxBodySize;
         if ($contentLength !== null && $contentLength > $maxSize) {
            $Package->reject("HTTP/1.1 413 Request Entity Too Large\r\n\r\n");
            return null;
         }
      }

      // @ Connection management (RFC 9112 §9.3).
      //   HTTP/1.0 closes by default unless `Connection: keep-alive`.
      if ($protocol === 'HTTP/1.0' && ! $keepAliveSeen) {
         $closeConnection = true;
      }

      // @ Build and return the parsed frame.
      $Frame = new self;
      $Frame->method = $method;
      $Frame->URI = $URI;
      $Frame->protocol = $protocol;
      $Frame->headerRaw = $header_raw;
      $Frame->fields = $fields;
      $Frame->contentLength = $contentLength;
      $Frame->chunked = $chunked;
      $Frame->expectContinue = $expectContinue;
      $Frame->contentType = $contentType;
      $Frame->multipartBoundary = $multipartBoundary;
      $Frame->hostValue = $hostValue;
      $Frame->closeConnection = $closeConnection;
      $Frame->separatorPosition = $separator_position;
      $Frame->length = $separator_position + 4 + ($contentLength ?? 0);

      // ? RFC 9112 §3.2.2: for absolute-form, the origin server MUST ignore
      //   the received Host header and use the authority of the request-target.
      //   Applied onto `$Frame` after construction so cached `$scans` entries
      //   are never mutated and `parse()` local SSA types remain monomorphic.
      if ($URI[0] !== '/' && $URI !== '*') {
         self::resolve($Package, $URI, $Frame);
      }

      return $Frame;
   }

   /**
    * The dash-boundary of a `multipart/form-data` media type, for HTTP/1.1 and HTTP/2 alike.
    *
    * @param string $type The whole `Content-Type` value.
    *
    * @return string `''` when the boundary is missing or malformed: the request is a `400`.
    */
   public static function delimit (string $type): string
   {
      $length = strlen($type);
      $offset = 0;

      // ! Skip the media-type prefix (`multipart/form-data`) when present:
      //   everything after the first `;` is a `;`-separated parameter list
      //   (RFC 9110 §5.6.6). A bare `boundary=...` fragment still scans from 0.
      $semi = strpos($type, ';');
      $eq = strpos($type, '=');
      if ($semi !== false && ($eq === false || $semi < $eq)) {
         $offset = $semi + 1;
      }

      // ! `tchar` (RFC 9110 §5.6.2) for parameter names; RFC 7578 §4.1 /
      //   RFC 2046 §5.1.1 `bcharsnospace` (and `bchars` with internal space
      //   when quoted; never trailing space) for boundary values.
      static $tchars =
         "!#$%&'*+-.^_`|~"
         . "0123456789"
         . "ABCDEFGHIJKLMNOPQRSTUVWXYZ"
         . "abcdefghijklmnopqrstuvwxyz";
      static $bcharsNoSpace =
         "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz"
         . "0123456789'()+_,-./:=?";
      static $bchars =
         "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz"
         . "0123456789'()+_,-./:=? ";

      $boundary = null;
      $quoted = false;

      // @@ Walk `;`-separated parameters in linear time (zero regex backtracking)
      while ($offset < $length) {
         $offset += strspn($type, " \t;", $offset);
         if ($offset >= $length) {
            break;
         }

         // @ Parameter name = token
         $nameLength = strspn($type, $tchars, $offset);
         if ($nameLength === 0 || ($type[$offset + $nameLength] ?? '') !== '=') {
            return '';
         }
         $isBoundary = $nameLength === 8
            && strncasecmp(substr($type, $offset, 8), 'boundary', 8) === 0;
         $offset += $nameLength + 1;

         // @ Parameter value = quoted-string | unquoted value
         if (($type[$offset] ?? '') === '"') {
            $offset++;
            $start = $offset;
            $closed = false;
            $hasBackslash = false;

            while ($offset < $length) {
               $offset += strcspn($type, '"\\', $offset);
               $octet = $type[$offset] ?? '';

               if ($octet === '"') {
                  $closed = true;
                  break;
               }
               if ($octet === '\\') {
                  $hasBackslash = true;
                  if ($offset + 1 >= $length) {
                     return '';
                  }
                  $offset += 2;
                  continue;
               }
            }

            // ? Unterminated quoted-string
            if ($closed === false) {
               return '';
            }

            $value = substr($type, $start, $offset - $start);
            $offset++;

            // ? Only OWS may trail a closing quote before `;` or end
            $offset += strspn($type, " \t", $offset);
            if ($offset < $length && $type[$offset] !== ';') {
               return '';
            }

            if ($isBoundary) {
               // ? Duplicate boundary parameter or backslash escape inside boundary
               if ($boundary !== null || $hasBackslash) {
                  return '';
               }
               $boundary = $value;
               $quoted = true;
            }
         }
         else {
            // @ Unquoted value: stops at `;` or OWS; stray `"` is malformed
            $valueLength = strcspn($type, "; \t\"", $offset);
            if ($valueLength === 0) {
               return '';
            }
            $value = substr($type, $offset, $valueLength);
            $offset += $valueLength;

            $offset += strspn($type, " \t", $offset);
            if ($offset < $length && $type[$offset] !== ';') {
               return '';
            }

            if ($isBoundary) {
               if ($boundary !== null) {
                  return '';
               }
               $boundary = $value;
               $quoted = false;
            }
         }
      }

      if ($boundary === null) {
         return '';
      }

      $boundaryLength = strlen($boundary);
      $allowed = $quoted ? $bchars : $bcharsNoSpace;
      if (
         $boundaryLength < 1
         || $boundaryLength > 70
         || strspn($boundary, $allowed) !== $boundaryLength
         || ($quoted && $boundary[$boundaryLength - 1] === ' ')
      ) {
         return '';
      }

      // :
      return "--{$boundary}";
   }
}
