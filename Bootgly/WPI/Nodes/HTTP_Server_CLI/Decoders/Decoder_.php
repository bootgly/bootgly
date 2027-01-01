<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders;


use function array_key_first;
use function array_key_last;
use function count;
use function intdiv;
use function preg_match;
use function stripos;
use function strncmp;
use function strpos;
use function strtolower;
use function substr;
use function substr_count;
use function time;
use Closure;
use WeakMap;

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Endpoints\Servers\Packages;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCP_Packages;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages\Transfer;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI as Server;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Exchange;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Header;


class Decoder_ extends Decoders
{
   /**
    * Most field lines a memoized head may carry (the per-connection template,
    * the shared L1 and `Request\Frame`'s scan memo): real repeated heads stay
    * well below it, and a long one would sit in worker memory unledgered.
    */
   public const int MEMOIZED = 32;
   /**
    * Maximum HTTP/1.1 pipelined requests admitted in one transport read or
    * while earlier responses remain undrained in `$pendingBuffer` (H-HSC-15,
    * CVE-2026-54273). Enforced here rather than in `TCP_Server_CLI\Packages`
    * so raw TCP and custom binary framers are never affected.
    */
   private const int MAX_PIPELINE = 64;
   /**
    * Maximum leading empty CRLF lines ignored prior to a request-line
    * (RFC 9112 §2.2) and absolute wall-second deadline for receiving a
    * complete HTTP/1.1 request head (H-HSC-16).
    */
   private const int MAX_LEADING_CRLF = 8;
   private const int HEADER_READ_TIMEOUT = 5;
   /**
    * Request field names a memo may retain.
    *
    * A keyword denylist is not a credential boundary — an application can
    * authenticate with any name it likes (`X-Access-Code`, `X-Tenant-Ref`), and
    * no list of substrings enumerates them. The boundary is inverted instead:
    * only these standard, non-credential names are known not to carry secrets,
    * and a block containing anything else is never memoized. Unknown means
    * potentially secret.
    *
    * `Referer` is deliberately absent — a referring URL routinely carries
    * tokens in its query, and it varies per request anyway, so the memo it
    * would serve does not exist.
    *
    * Shared with `Request\Frame`, which memoizes the same blocks one layer up.
    *
    * @var array<string,true>
    */
   public const array MEMOIZABLE = [
      'accept' => true,
      'accept-charset' => true,
      'accept-encoding' => true,
      'accept-language' => true,
      'cache-control' => true,
      'connection' => true,
      'content-length' => true,
      'content-type' => true,
      'dnt' => true,
      'expect' => true,
      'from' => true,
      'host' => true,
      'if-match' => true,
      'if-modified-since' => true,
      'if-none-match' => true,
      'if-range' => true,
      'if-unmodified-since' => true,
      'keep-alive' => true,
      'max-forwards' => true,
      'origin' => true,
      'pragma' => true,
      'priority' => true,
      'purpose' => true,
      'range' => true,
      'sec-ch-ua' => true,
      'sec-ch-ua-mobile' => true,
      'sec-ch-ua-platform' => true,
      'sec-fetch-dest' => true,
      'sec-fetch-mode' => true,
      'sec-fetch-site' => true,
      'sec-fetch-user' => true,
      'sec-purpose' => true,
      'te' => true,
      'transfer-encoding' => true,
      'upgrade-insecure-requests' => true,
      'user-agent' => true,
      'via' => true,
      'x-forwarded-for' => true,
      'x-forwarded-host' => true,
      'x-forwarded-proto' => true,
      'x-real-ip' => true,
      'x-requested-with' => true,
   ];

   // * Metadata
   /**
    * Cumulative leading CRLF lines received before a request-line, per
    * connection Package (guards against slow `\r\n` drips bypassing carry).
    *
    * @var null|WeakMap<TCP_Packages, array{start: int, lines: int}>
    */
   private null|WeakMap $Padding = null;
   //   1-slot worker-wide pool for idle HTTP/1.1 `Request` instances: an
   //   answered connection returns its `Request` here in `Encoder_::encode()`,
   //   leaving `$Package->decoded = null` while idle (0 B per idle conn) and
   //   keeping the active `Request` L1-hot across requests. Typed `mixed` so
   //   the by-reference alias in `Encoder_` avoids per-request typed-ref
   //   property verification (`zend_verify_property_type`) on the hot path.
   /** @var null|Request */
   private static mixed $Pool = null;
   //   Requests that ever started a deferred Fiber or took a deferred/finished
   //   early exit: permanently ineligible for `self::$Pool` for their lifetime
   //   so pipelined reuse (`E2E_Deferred/1.7`) or later `States::Rejected`/`h2c`
   //   returns can never launder an escaped `Request` into the worker pool
   //   while a live or buried Fiber still holds it (R3-SEC-1).
   /**
    * @var null|WeakMap<Request, true>
    * @phpstan-ignore property.unusedType (populated by reference from Encoder_ and Encoder_Testing)
    */
   private static mixed $Tainted = null;
   //   Reference alias to `TCP_Packages::$pipelineDepth`, bound once per worker
   //   so the per-request hot path reads an inline static int with zero calls.
   /** @var int */
   private static mixed $pipelineDepth = 0;
   //   Reference alias to `TCP_Packages::$rebound`, bound once per worker so
   //   `$Package instanceof Connection` short-circuits unless peer-rebound.
   private static bool $rebound = false;
   //   Reference alias to `TCP_Packages::$hasPendingResponses`, bound once per
   //   worker so pipelined HTTP/1.1 skips the `$Package->pendingResponses`
   //   virtual hook unless at least one response is queued.
   private static bool $hasPendingResponses = false;
   //   Reference aliases to monotonic registry allocation flags so empty-registry
   //   cold recycle paths skip `self::detach()` with zero cross-class calls.
   private static bool $exchangeSnapshots = false;
   private static bool $cancellationOwners = false;
   private static bool $ownershipScopes = false;
   private static bool $bound = false;
   /** @var null|Closure(object): bool */
   private static null|Closure $HasPending = null;
   /** @var null|Closure(TCP_Packages): int */
   private static null|Closure $Owed = null;
   /** @var null|Closure(TCP_Packages, int): (null|Connection) */
   private static null|Closure $ArmDeadline = null;
   /** @var null|Closure(Connection): void */
   private static null|Closure $EnrollCarry = null;
   /** @var null|Closure(Request): void */
   private static null|Closure $QuarantineExchange = null;

   public function decode (Packages $Package, string $buffer, int $size): States
   {
      /** @var array<string,Request> $inputs */
      static $inputs = [];    // @ L1 cache — cleartext connections (stable/hot keys)
      /** @var array<string,Request> $encrypted */
      static $encrypted = []; // @ L1 cache — TLS connections (RFC 9110 §7.4 scheme parity)
      /** @var TCP_Packages $Package */
      if (self::$bound === false) {
         self::bind();
      }
      $Connection = (self::$rebound === false && $Package instanceof Connection) ? $Package : null;

      // ? Backpressured pipeline cap (H-HSC-15): reject BEFORE decoding when
      //   earlier responses remain undrained and owed responses hit `MAX_PIPELINE`,
      //   so multipart uploads or handlers never leak temp files/quota.
      if (
         ($Package->pendingBuffer !== '' || (self::$hasPendingResponses && self::$HasPending !== null && (self::$HasPending)($Package)))
         && self::tally($Package) >= self::MAX_PIPELINE
      ) {
         ($Connection ?? $Package->Connection)->close();
         $Package->consumed = 0;

         return States::Rejected;
      }

      // ? RFC 7230 §3.5 / RFC 9112 §2.2 robustness: ignore leading empty
      //   CRLF line(s) prior to the request-line, bounded in count and wall
      //   time so slow `\r\n` drips cannot hold a slot with an empty carry.
      $skipped = 0;
      if ($buffer[0] === "\r") {
         while (substr($buffer, $skipped, 2) === "\r\n") {
            $skipped += 2;
            if ($skipped > self::MAX_LEADING_CRLF * 2) {
               if ($this->Padding !== null) {
                  unset($this->Padding[$Package]);
               }
               $Package->reject("HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
               $Package->consumed = 0;

               return States::Rejected;
            }
         }

         // ? Only padding (or padding + a trailing split `\r` of the next CRLF)
         //   in this event: consume complete `\r\n` pairs, keep any trailing
         //   `\r` in carry for reassembly, arm the head-read deadline, and
         //   reject once cumulative lines or wall time exceed their bounds.
         $trailingCR = $size - $skipped === 1 && $buffer[$skipped] === "\r";
         if ($skipped >= $size || $trailingCR) {
            if ($skipped > 0) {
               $this->Padding ??= new WeakMap;
               $now = time();
               $entry = $this->Padding[$Package] ?? ['start' => $now, 'lines' => 0];
               $entry['lines'] += intdiv($skipped, 2);
               $this->Padding[$Package] = $entry;

               if (
                  $entry['lines'] > self::MAX_LEADING_CRLF
                  || ($now - $entry['start']) >= self::HEADER_READ_TIMEOUT
               ) {
                  unset($this->Padding[$Package]);
                  $Package->reject("HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
                  $Package->consumed = 0;

                  return States::Rejected;
               }
            }

            self::arm($Package);
            $Package->consumed = $skipped;

            return States::Incomplete;
         }

         if ($skipped > 0) {
            if ($this->Padding !== null && isSet($this->Padding[$Package])) {
               $entry = $this->Padding[$Package];
               unset($this->Padding[$Package]);
               if ($entry['lines'] + intdiv($skipped, 2) > self::MAX_LEADING_CRLF) {
                  $Package->reject("HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
                  $Package->consumed = 0;

                  return States::Rejected;
               }
            }
            $buffer = substr($buffer, $skipped);
            $size -= $skipped;
         }
      }
      else if ($this->Padding !== null && isSet($this->Padding[$Package])) {
         unset($this->Padding[$Package]);
      }

      // ? Pipeline flood guards (H-HSC-15, CVE-2026-54273):
      //   1. Pre-flight on the first pipelined sub-request (`$dispatches === 1`,
      //      after Request #1 finished synchronously without installing a
      //      stateful decoder like `Decoder_Holding`): reject a read packing
      //      >= 64 more bodyless (or single `Content-Length: 0`) heads (>= 65
      //      total) in O(n). Using `finish()` flushes Request #1's gathered
      //      response cleanly before closing — never silently dropping an
      //      already-executed response and never appending an unsolicited extra
      //      status line behind it.
      //   2. In-read cap AFTER 64 completed dispatches: an incomplete 65th tail
      //      is carried after flushing all 64 responses (or rejected 431 once
      //      >= 16 KiB); a complete 65th head is rejected with 429 behind the
      //      flushed 64 responses.
      $dispatches = self::$pipelineDepth;
      if ($dispatches !== 0) {
         if (
            $dispatches === 1
            && $size >= 1024
            && substr_count($buffer, "\r\n\r\n") >= self::MAX_PIPELINE
         ) {
            $scan = 0;
            $heads = 0;
            while ($heads < self::MAX_PIPELINE && $scan < $size) {
               if ($buffer[$scan] === "\r") {
                  $pad = 0;
                  while (substr($buffer, $scan + $pad, 2) === "\r\n") {
                     $pad += 2;
                     if ($pad > self::MAX_LEADING_CRLF * 2) {
                        break 2;
                     }
                  }
                  $scan += $pad;
                  if ($scan >= $size) {
                     break;
                  }
               }
               $end = strpos($buffer, "\r\n\r\n", $scan);
               if ($end === false || $end === $scan) {
                  break;
               }
               $head = substr($buffer, $scan, $end - $scan);
               if (stripos($head, "\r\ntransfer-encoding:") !== false) {
                  break;
               }
               $clPos = stripos($head, "\r\ncontent-length:");
               if (
                  $clPos !== false
                  && (
                     stripos($head, "\r\ncontent-length:", $clPos + 17) !== false
                     || preg_match('/\A\r\ncontent-length:[ \t]*0+[ \t]*(?:\r\n|\z)/i', substr($head, $clPos)) !== 1
                  )
               ) {
                  break;
               }
               $heads++;
               $scan = $end + 4;
            }
            if ($heads >= self::MAX_PIPELINE) {
               if ($Package->pendingBuffer !== '' || (self::$hasPendingResponses && self::$HasPending !== null && (self::$HasPending)($Package))) {
                  ($Connection ?? $Package->Connection)->close();
               }
               else {
                  // @ Flush Request #1's gathered response cleanly before closing
                  //   (never silently discard an already-executed response, and
                  //   never append an unsolicited extra status line to the flood).
                  $Package->finish();
               }
               $Package->consumed = 0;

               return States::Rejected;
            }
         }
         else if ($dispatches >= self::MAX_PIPELINE) {
            if (strpos($buffer, "\r\n\r\n") === false) {
               if ($size >= 16_384) {
                  $Package->reject("HTTP/1.1 431 Request Header Fields Too Large\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
                  $Package->consumed = 0;

                  return States::Rejected;
               }
               self::arm($Package);
               $Package->consumed = $skipped;

               return States::Incomplete;
            }

            $Package->reject("HTTP/1.1 429 Too Many Requests\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
            $Package->consumed = 0;

            return States::Rejected;
         }
      }

      // ? L0 — a non-null per-connection Template can only be installed
      //   after one exact, complete, bodyless HTTP/1 request passed every
      //   memo-retention guard below. Adopt an exact consecutive repeat
      //   before shared-cache and h2c-miss scaffolding; CRLF padding was
      //   already normalized above and remains part of consumed accounting.
      if ($Package->Template !== null && $buffer === $Package->known) {
         /** @var Request $Template */
         $Template = $Package->Template;
         /** @var null|Request $Request */
         $Request = $Package->decoded;
         if ($Request === null) {
            $Request = self::$Pool;
            if ($Request !== null) {
               self::$Pool = null;
            }
            else {
               $Request = new Request;
            }
            $Package->decoded = $Request;
         }
         $Peer = $Connection ?? $Package->Connection;
         $Request->assume($Template, $Peer);
         if (self::$ownershipScopes && Ownership::inspect($Request, $Request->Header, $Request->Body)) {
            $Request = new Request;
            $Package->decoded = $Request;
            $Request->assume($Template, $Peer);
         }
         Server::$Request = $Request;

         $Package->consumed = $size + $skipped;
         return States::Complete;
      }

      // ? h2c prior-knowledge neutral sniffing (RFC 9113 §3.3, cleartext only).
      //   Carry any valid < 24-byte prefix of the HTTP/2 connection preface
      //   under `HEADER_READ_TIMEOUT` until all 24 octets arrive (so a 14-byte
      //   `"PRI * HTTP/2.0"` stall cannot enter `Decoder_HTTP2` and escape the
      //   head-read deadline). Over TLS, HTTP/2 is chosen by ALPN alone (RFC 9113 §3.2).
      if (
         $buffer[0] === 'P'
         && Server::$enableHTTP2
         && ($Connection ??= $Package->Connection)->encrypted === false
         && $Connection->writes === 0
         && (Server::$modes[$Connection->listener] ?? Server::$protocols) !== Protocols::HTTP1
      ) {
         if ($size < 24 && strncmp($buffer, HTTP2::PREFACE, $size) === 0) {
            self::arm($Package);
            $Package->consumed = $skipped;
            return States::Incomplete;
         }
      }

      // ? L0 — per-connection consecutive-repeat template. One exact-input
      //   compare fronts the shared L1: an identical CONSECUTIVE repeat
      //   (fixed keep-alive API clients, benchmark loads) adopts without
      //   query classification, key hashing or LRU work. Unlike the shared
      //   L1, the L0 key MAY carry a query and MAY come from a reassembled
      //   event — churn and memory stay confined to this connection
      //   (self-inflicted; key bounded at 2,048 bytes). The compare is in
      //   trimmed space, so a repeat with/without stray padding still hits.
      // ? Requests carrying a BODY or any field outside `MEMOIZABLE` are memoized
      //   nowhere (L0 key, L0 template, shared L1). Both layers retain the RAW
      //   request bytes and a cloned Request built from them, so a credential —
      //   or any secret a small POST body happens to carry — would sit in worker
      //   memory long after the request ended. Neither is traffic the memo exists
      //   for: it pays off on byte-identical keep-alive repeats of public,
      //   bodyless requests, which carry standard fields only.
      $sensitive = false;

      // ! A stored key is memoizable by construction (it is only ever written
      //   below, after this classification), so a repeat needs no scan at all —
      //   the hot keep-alive path pays one string compare.
      $repeat = ($Package->known !== '' && $buffer === $Package->known);
      if ($repeat) {
         /** @var null|Request $Template */
         $Template = $Package->Template;
      }
      else {
         // ! Body bytes present in the blob that WOULD be memoized. This asks the
         //   retention question directly instead of trusting a declared length,
         //   and short-circuits pipelined reads before scanning for `?`.
         $separator = strpos($buffer, "\r\n\r\n");
         $sensitive = $separator === false || $separator + 4 < $size;

         // ? A query is the one part of a target that routinely carries
         //   credentials (`?code=`, `?token=`). The shared L1 already refused
         //   such keys as attacker-mutable churn; the per-connection L0 kept
         //   them, so the raw query sat in worker memory until the next
         //   request replaced it.
         $line = false;
         if ($sensitive === false) {
            $line = strpos($buffer, "\r\n");
            $query = strpos($buffer, '?');
            $sensitive = $query !== false && $line !== false && $query < $line;
         }

         // @@ Every field name must be one the memo may retain, and at most
         //    `MEMOIZED` of them. Bounded by the head itself and paid on the
         //    miss path only.
         $offset = $sensitive ? false : $line;
         $lines = 0;
         while ($offset !== false && $offset < $separator) {
            $offset += 2;
            if (++$lines > self::MEMOIZED) {
               $sensitive = true;
               break;
            }

            $colon = strpos($buffer, ':', $offset);
            $line = strpos($buffer, "\r\n", $offset);

            if ($colon === false || $line === false || $colon > $line) {
               $sensitive = true;
               break;
            }
            if (isSet(self::MEMOIZABLE[strtolower(substr($buffer, $offset, $colon - $offset))]) === false) {
               $sensitive = true;
               break;
            }

            $offset = $line;
         }

         // @ Churn: re-key to this event's bytes; drop the stale template.
         //   Unique-target traffic pays one refcount assign per request and
         //   never builds a template (see the second-sighting store below).
         $Template = null;
         $Package->known = ($sensitive === false && $size <= 2048) ? $buffer : '';
         $Package->Template = null;
      }

      // ! Reassembled events are never L1-cached: their keys are
      //   attacker-mutable at packet granularity (any request split into
      //   two packets would churn the LRU) with no benign hit-rate benefit.
      //   An L0 hit needs no classification at all.
      //   Partition L1 by transport encryption (`$inputs` cleartext,
      //   `$encrypted` TLS) without static-variable references (which trip
      //   PHP 8.5 tracing JIT) so plain and TLS listeners in the same worker
      //   never share absolute-form targets across schemes.
      $Connection ??= $Package->Connection;
      $isEncrypted = $Connection->encrypted;
      $cacheable = (
         $sensitive === false
         && $Template === null
         && $Package->carried === false
         && $size <= 2048
      );
      $cacheKey = null;
      if ($cacheable) {
         // ?! Exact-input lookup FIRST: stored keys can never carry a
         //    request-line query (the store below classifies before writing),
         //    so a hit both proves cacheability and skips the per-request '?'
         //    scan entirely. Only misses pay the classification.
         $hit = $isEncrypted ? isSet($encrypted[$buffer]) : isSet($inputs[$buffer]);
         if ($hit) {
            $cacheKey = $buffer;
         }
         else {
            // @ Do not cache query-bearing targets. They are attacker-mutable
            //   and create one-shot key churn that evicts hot entries with no
            //   hit-rate benefit (DoS amplification vector).
            $queryMark = strpos($buffer, '?');
            if ($queryMark !== false) {
               $requestLineEnd = strpos($buffer, "\r\n");
               if ($requestLineEnd === false || $queryMark < $requestLineEnd) {
                  $cacheable = false;
               }
            }

            $cacheKey = (!$cacheable) ? null : $buffer;
         }
      }

      // ? Check the shared cache
      if ($cacheKey !== null) {
         if ($isEncrypted) {
            if (isSet($encrypted[$cacheKey])) {
               /** @var Request $Template */
               $Template = $encrypted[$cacheKey];
               if (array_key_last($encrypted) !== $cacheKey) {
                  unset($encrypted[$cacheKey]);
                  $encrypted[$cacheKey] = $Template;
               }
               $Package->Template = $Template;
            }
         }
         else if (isSet($inputs[$cacheKey])) {
            /** @var Request $Template */
            $Template = $inputs[$cacheKey];
            // @ LRU touch on hit (move to tail) — skipped when the key is
            //   already the most recent (single-hot-key workloads).
            if (array_key_last($inputs) !== $cacheKey) {
               unset($inputs[$cacheKey]);
               $inputs[$cacheKey] = $Template;
            }
            $Package->Template = $Template;
         }
      }

      // ?: Unified hit path — L0 or L1 template adoption.
      if ($Template !== null) {
         // ! Security: never serve the cached template directly. Handler /
         //   middleware mutations (attributes, Header writes, auth decisions)
         //   would persist on it and leak to every future connection that
         //   sends byte-identical headers.
         //   Instead of `clone $Template` (allocates Request + Header + Body
         //   per hit), each connection borrows the worker-pooled Request for
         //   the active turn (`$Package->decoded`, returned on encode exit):
         //   `assume()` overwrites every decode-derived member from the
         //   template and scrubs all per-request state unconditionally — no
         //   state survives between requests on the same or different
         //   connections.
         //   See tests/Security/03.01-decoder_cache_shared_request_across_connections.Test.php
         /** @var null|Request $Request */
         $Request = $Package->decoded;
         if ($Request === null) {
            $Request = self::$Pool;
            if ($Request !== null) {
               self::$Pool = null;
            }
            else {
               $Request = new Request;
            }
            $Package->decoded = $Request;
         }
         $Request->assume($Template, $Connection);
         if (self::$ownershipScopes && Ownership::inspect($Request, $Request->Header, $Request->Body)) {
            $Request = new Request;
            $Package->decoded = $Request;
            $Request->assume($Template, $Connection);
         }
         Server::$Request = $Request;

         $Package->consumed = $size + $skipped;
         return States::Complete;
      }

      // ! Decode the miss into the checked-out Request — no per-request
      //   allocation. While THIS connection's body decode is paused or its
      //   head is Incomplete, `$Package->decoded` keeps exclusive ownership
      //   (self::$Pool stays null, so other connections allocate their own
      //   instances without aliasing).
      /** @var null|Request $Request */
      $Request = $Package->decoded;
      if ($Request === null) {
         $Request = self::$Pool;
         if ($Request !== null) {
            self::$Pool = null;
         }
         else {
            $Request = new Request;
         }
         $Package->decoded = $Request;
      }
      // ?! Unconditional straight-line scrub: clears every per-request
      //    accumulator and Body on the hot path; cold Incomplete/Rejected/h2c
      //    exits in `Request::decode()` call `clear()` for head/peer metadata.
      $Request->reset();
      if (self::$ownershipScopes && Ownership::inspect($Request, $Request->Header, $Request->Body)) {
         $Request = new Request;
         $Package->decoded = $Request;
      }

      // @
      $state = $Request->decode($Package, $buffer, $size);
      $length = $Package->consumed;

      // ! Account the skipped request-line padding as consumed (every
      //   `decode()` outcome writes `consumed` in trimmed-buffer space).
      if ($skipped > 0) {
         $Package->consumed += $skipped;
      }

      // ! Publish the response-phase pointer: the encoder and the response
      //   cycle read the worker-global cell — on every Complete, including
      //   Complete-with-waiting-body (the encoder reads `Body->waiting`
      //   from it to defer the response). Never on Rejected (no encoder
      //   runs) nor Incomplete — and never when `decode()` switched
      //   protocols: the h2c preface delegates into `Decoder_HTTP2`, which
      //   publishes its own per-stream Request; overwriting it with the
      //   preface-detector instance (stream 0) would make the encoder
      //   serialize HTTP/1 bytes onto an HTTP/2 connection. Recycle rejected
      //   and unused preface-detector Requests immediately back into `self::$Pool`.
      if ($state === States::Complete && $Package->decoded === $Request) {
         Server::$Request = $Request;
      }
      else if (
         $state === States::Rejected
         && $Package->decoded === $Request
         && $Package->Decoder === null
         && $Request->Body->waiting === false
         && ($Package->lingering > 0 || $Package->closeAfterDrain)
      ) {
         $Package->decoded = null;
         if (
            self::$Pool === null
            && (self::$Tainted === null || isSet(self::$Tainted[$Request]) === false)
         ) {
            if (Exchange::release($Request) !== null) {
               if (self::$exchangeSnapshots || self::$cancellationOwners) {
                  self::detach($Request);
               }
            }
            else if (
               (
                  self::$exchangeSnapshots === false
                  && self::$cancellationOwners === false
                  && self::$ownershipScopes === false
               )
               || self::detach($Request)
            ) {
               self::$Pool = $Request;
            }
         }
      }
      else if (
         $Package->decoded !== $Request
         && self::$Pool === null
         && (self::$Tainted === null || isSet(self::$Tainted[$Request]) === false)
      ) {
         $Request->scrub();
         $Request->shed();
         if (Exchange::release($Request) !== null) {
            if (self::$exchangeSnapshots || self::$cancellationOwners) {
               self::detach($Request);
            }
         }
         else if (
            (
               self::$exchangeSnapshots === false
               && self::$cancellationOwners === false
               && self::$ownershipScopes === false
            )
            || self::detach($Request)
         ) {
            self::$Pool = $Request;
         }
      }

      // @ Write to local cache
      // Skip caching when the read was not exactly one complete request
      // (a pipelined batch would store the whole batch as the template of
      // its first request and hits would then drop the tail), when Body is
      // waiting for more data (chunked/streaming), when the request decoded
      // as streaming multipart (the inline full-body path completes with
      // `streaming === true` and its uploads live only on THIS instance —
      // a template clone scrubs `_files`, so adopting it would silently
      // drop the repeat's upload) or when this read installed a
      // per-connection decoder (e.g. the HTTP/2 preface switch) —
      // protocol-switch bytes must never be served as an HTTP/1.1 template.
      if ($state === States::Complete
         && $Package->Decoder === null
         && $length > 0
         && $length === $size
         && ! $Request->Body->waiting
         && ! $Request->Body->streaming
      ) {
         if ($cacheKey !== null) {
            // ! Intentional bare read — the URL property hook derives and
            //   memoizes the private `_URL` as its side effect, so the clone
            //   below carries a warmed routing target: every future L1
            //   hit's Router read then fast-returns instead of re-running the
            //   URL derivation per request. Same bytes, same base — same URL.
            $Request->URL; // @phpstan-ignore expr.resultUnused (hook side effect: memoizes the private _URL)
            $Clone = clone $Request;
            if ($isEncrypted) {
               $encrypted[$cacheKey] = $Clone;
               if (count($encrypted) > 512) {
                  $oldestKey = array_key_first($encrypted);
                  unset($encrypted[$oldestKey]);
               }
            }
            else {
               $inputs[$cacheKey] = $Clone;
               if (count($inputs) > 512) {
                  // @ Cache is deliberately bounded (max 513 before eviction), so this
                  //   eviction path is stable in practice. If capacity grows materially,
                  //   replace this with a dedicated hash + linked-list LRU.
                  $oldestKey = array_key_first($inputs);
                  unset($inputs[$oldestKey]);
               }
            }
            // @ Share the clone with the connection's L0 (`known` already
            //   holds these bytes): the next identical repeat adopts it
            //   without touching the shared cache.
            $Package->Template = $Clone;
         }
         else if ($repeat) {
            // @ L0-only store (query-bearing or reassembled keys the shared
            //   cache refuses): SECOND consecutive sighting of these bytes —
            //   first sightings never pay the clone, so unique-target churn
            //   costs no allocation. `$repeat` implies `known === $buffer`
            //   (bounded at store time by the churn write above).
            $Request->URL; // @phpstan-ignore expr.resultUnused (hook side effect: memoizes the private _URL)
            $Package->Template = clone $Request;
         }
      }

      // ? Incomplete HTTP/1.1 head (no body/protocol decoder took over): arm
      //   the absolute header-read deadline once so slowloris drips time out.
      if ($state === States::Incomplete && $Package->Decoder === null) {
         self::arm($Package);
      }

      return $state;
   }

   /**
    * Detach weak lifecycle/cancellation registries from a recycled Request and
    * report whether the instance is clean to park in the worker pool.
    */
   private static function detach (Request $Request): bool
   {
      $Header = $Request->Header;
      $Body = $Request->Body;

      $dirty = false;
      $rounds = 0;
      do {
         $released = Exchange::release($Request) !== null;
         $untracked = Exchange::untrack($Request, $Header, $Body);
         $unlinked = Cancellation::unlink($Request, $Header, $Body);
         $changed = $released || $untracked || $unlinked;
         if ($changed) {
            $dirty = true;
         }
      }
      while ($changed && ++$rounds < 8);

      if ($changed) {
         $QuarantineExchange = self::$QuarantineExchange ??= Closure::bind(
            static function (Request $Request): void {
               if ($Request->Exchange !== null) {
                  Throwables::quarantine($Request->Exchange);
                  $Request->Exchange = null;
               }
            },
            null,
            Request::class
         );
         $QuarantineExchange($Request);
         Exchange::untrack($Request, $Header, $Body, true);
         Cancellation::unlink($Request, $Header, $Body, true);
      }

      return $dirty === false
         && Ownership::inspect($Request, $Header, $Body) === false;
   }

   /** Alias `TCP_Packages::$pipelineDepth` and `TCP_Packages::$rebound` once per worker process. */
   private static function bind (): void
   {
      self::$bound = true;
      $Ref = Closure::bind(
         static function & (): mixed {
            return TCP_Packages::$pipelineDepth;
         },
         null,
         TCP_Packages::class
      );
      self::$pipelineDepth = &$Ref();
      $ReboundRef = Closure::bind(
         static function & (): bool {
            return TCP_Packages::$rebound;
         },
         null,
         TCP_Packages::class
      );
      self::$rebound = &$ReboundRef();
      $PendingResponsesRef = Closure::bind(
         static function & (): bool {
            return TCP_Packages::$hasPendingResponses;
         },
         null,
         TCP_Packages::class
      );
      self::$hasPendingResponses = &$PendingResponsesRef();
      Exchange::watch(Request::class);
      Exchange::watch(Header::class);
      Exchange::watch(Body::class);
      Cancellation::watch(Request::class);
      Cancellation::watch(Header::class);
      Cancellation::watch(Body::class);
      Ownership::watch(Request::class);
      Ownership::watch(Header::class);
      Ownership::watch(Body::class);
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
      $OwnershipRef = Closure::bind(
         static function & (): bool {
            return Ownership::$tracked;
         },
         null,
         Ownership::class
      );
      self::$ownershipScopes = &$OwnershipRef();
      self::$HasPending = Closure::bind(
         static function (object $Package): bool {
            if (TCP_Packages::$PendingWatch === null || count(TCP_Packages::$PendingWatch) === 0) {
               TCP_Packages::$PendingWatch = null;
               TCP_Packages::$hasPendingResponses = false;

               return false;
            }
            /** @var TCP_Packages $Package */
            return $Package->Transfer !== null && $Package->Transfer->pendingResponses !== [];
         },
         null,
         TCP_Packages::class
      );
   }
   /** Read owed responses still buffered in `$pendingBuffer`/`$pendingResponses`. */
   private static function tally (TCP_Packages $Package): int
   {
      self::$Owed ??= Closure::bind(
         static fn (TCP_Packages $Package): int => $Package->Transfer !== null ? $Package->Transfer->owedResponses : 0,
         null,
         TCP_Packages::class
      );

      return (self::$Owed)($Package);
   }
   /** Arm the absolute HTTP/1.1 header-read deadline once on `$Package`. */
   private static function arm (TCP_Packages $Package): void
   {
      self::$ArmDeadline ??= Closure::bind(
         static function (TCP_Packages $Package, int $timeout): null|Connection {
            $Transfer = $Package->Transfer ??= new Transfer;
            if ($Transfer->carryStarted === 0) {
               $now = time();
               $Transfer->carryStarted = $now;
               $Transfer->carryDeadline = $now + $timeout;
            }

            return (TCP_Packages::$rebound === false && $Package instanceof Connection)
               ? $Package
               : ((TCP_Packages::$Peers !== null ? (TCP_Packages::$Peers[$Package] ?? null) : null)
                  ?? ($Package instanceof Connection ? $Package : null));
         },
         null,
         TCP_Packages::class
      );
      $Connection = (self::$ArmDeadline)($Package, self::HEADER_READ_TIMEOUT);

      if ($Connection !== null) {
         self::$EnrollCarry ??= Closure::bind(
            static function (Connection $Connection): void {
               Connections::enroll($Connection, false);
            },
            null,
            Connections::class
         );
         (self::$EnrollCarry)($Connection);
      }
   }
}
