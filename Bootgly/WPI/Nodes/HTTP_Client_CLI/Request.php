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


use function is_array;
use function is_string;
use function strcspn;
use function strlen;
use function strspn;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Raw\Body;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Raw\Header;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response\Decoder;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Stream;


/**
 * An HTTP client request: its request line, header fields and body, and the
 * transport state of its dispatch.
 *
 * A debug dump never shows the memoized wire encoding, which carries the
 * credential header lines (see `Raw\Header`), nor the response bytes still
 * pending decode. The body is shown as it is.
 */
class Request
{
   use Redactable;


   // * Config
   // ...

   // * Data
   public protected(set) Header $Header;
   public protected(set) Body $Body;

   // | HTTP Request
   public string $method;
   public string $URI;
   public string $protocol;
   /**
    * @var array<string,string|array<int,string>>
    */
   public array $headers {
      get => $this->Header->fields;
   }
   public string $body {
      get => $this->Body->raw;
   }
   // | Transport
   public Response $Response;
   /** @var Decoder */
   public Decoder $Decoder;
   /** Streaming state (non-null only when `$Sink`, `$Source`, or `$idleTimeout` is set). */
   public null|Stream $Stream = null;
   /** Whether this call was explicitly cancelled (prevents late connect/retry). */
   public bool $cancelled = false;
   /** Wire head bytes counted on the current HTTP/1.1 leg (status line + headers + interims). */
   public int $headBytes = 0;

   // * Metadata
   /** RFC 9110 §5.6.2 token alphabet accepted for extension methods too. */
   private const string METHOD =
      "!#$%&'*+-.^_`|~"
      . '0123456789'
      . 'abcdefghijklmnopqrstuvwxyz'
      . 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
   /**
    * Representation fields that describe a body: they leave with it when a
    * redirect changes the method (RFC 9110 §15.4, Fetch "request-body-header
    * names"), plus the framing and `Expect` that only a body can have.
    *
    * @var array<int,string>
    */
   private const array PAYLOAD = [
      'content-digest',
      'content-encoding',
      'content-language',
      'content-length',
      'content-location',
      'content-type',
      'digest',
      'expect',
      'repr-digest',
      'transfer-encoding',
   ];
   /** C0, SP, DEL, backslash and fragment marker never enter a request-target. */
   private const string TARGET_INVALID =
      "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F"
      . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F"
      . "\x20\x7F\\#";
   // | Transport
   /** Response bytes read but not yet decoded — a head split across reads carries its `Set-Cookie`. */
   #[Secret]
   public string $pendingBuffer;
   /** Connection state: 'idle' | 'waiting' | 'waiting-100-continue' | 'redirect' */
   public string $connectionState;
   public bool $completed;
   public int $bytesReceived;
   /** Interim (1xx) responses received for the current response leg (see `HTTP_Client_CLI::INTERIM_LIMIT`). */
   public int $interims;
   // | Encoder
   /** Encoded wire bytes memoized for re-dispatch, or null when stale. */
   #[Secret]
   public null|string $encoded;
   /** Origin host the memoized encoding was built for. */
   public null|string $encodedHost;
   /** Origin port the memoized encoding was built for. */
   public null|int $encodedPort;
   // | Redirect
   public int $redirectCount;
   /** Redirect status code that led to the current hop (`0` for the initial hop). */
   public int $redirectCode;
   /** Whether the current hop stayed on the previous leg's origin (`true` on initial hop & same-origin redirect). */
   public bool $redirectSame;
   /** Whether any earlier hop in this request chain answered from a `Scopes::Public` IP. */
   public bool $tainted;
   /** Canonical lowercased host of the initial request origin. */
   public string $originHost;
   /** Port of the initial request origin. */
   public int $originPort;
   /** Whether the initial request origin used HTTPS. */
   public bool $originSecure;
   public string $originalMethod;
   public string $originalBody;
   /** @var array{host:string,name:string,port:int,path:string,secure:bool,same:bool}|null */
   public null|array $redirectTarget;
   // | Timeout
   public float $sentAt;
   /**
    * Response-deadline timer IDs armed for the current dispatch, one per clock
    * domain. Withdrawn when the request is re-dispatched or concludes.
    *
    * @var array<int,int>
    */
   public array $timers;
   // | Origin
   /** The origin of the client it was made for (`HTTP_Client_CLI->origin`), or the one a redirect hop took it to. */
   public int $origin;
   // | Pool
   /** Whether this request was dispatched on a reused (pooled) connection. */
   public bool $reused;
   /** Whether the stale-reuse replay was already consumed. */
   public bool $replayed;
   // | Retry
   public int $retryCount;
   /** Wall-clock start of the retry campaign (0.0 = no retry yet). */
   public float $retryStartedAt;


   public function __construct ()
   {
      $this->Header = new Header;
      $this->Body = new Body;

      // * Config
      // ...

      // * Data
      $this->method = 'GET';
      $this->URI = '/';
      $this->protocol = 'HTTP/1.1';

      // | Transport
      $this->Response = new Response;
      $this->Decoder = new Decoder_;
      $this->Stream = null;
      $this->cancelled = false;
      $this->headBytes = 0;

      // * Metadata
      $this->pendingBuffer = '';
      $this->connectionState = 'idle';
      $this->completed = false;
      $this->bytesReceived = 0;
      $this->interims = 0;
      // | Encoder
      $this->encoded = null;
      $this->encodedHost = null;
      $this->encodedPort = null;
      // | Redirect
      $this->redirectCount = 0;
      $this->redirectCode = 0;
      $this->redirectSame = true;
      $this->tainted = false;
      $this->originHost = '';
      $this->originPort = 0;
      $this->originSecure = false;
      $this->originalMethod = '';
      $this->originalBody = '';
      $this->redirectTarget = null;
      // | Timeout
      $this->sentAt = 0.0;
      $this->timers = [];
      // | Origin
      $this->origin = 0;
      // | Pool
      $this->reused = false;
      $this->replayed = false;
      // | Retry
      $this->retryCount = 0;
      $this->retryStartedAt = 0.0;
   }

   /**
    * Check whether values can form a safe outbound HTTP request-line or the
    * equivalent HTTP/2 `:method` / `:path` pseudo-headers.
    *
    * The client contract is origin-form (`/path?query`) plus the RFC asterisk
    * form for `OPTIONS *`. Absolute/authority forms are intentionally absent:
    * this client connects to the origin configured on the node, not a proxy.
    *
    * @return bool True when all supplied request-line values are valid.
    */
   public static function check (
      string $method,
      string $URI,
      null|string $protocol = null
   ): bool
   {
      if (
         $method === ''
         || strspn($method, self::METHOD) !== strlen($method)
      ) {
         return false;
      }

      if ($URI === '*') {
         if ($method !== 'OPTIONS') {
            return false;
         }
      }
      else if (
         $URI === ''
         || $URI[0] !== '/'
         || strcspn($URI, self::TARGET_INVALID) !== strlen($URI)
      ) {
         return false;
      }

      return $protocol === null
         || $protocol === 'HTTP/1.1'
         || $protocol === 'HTTP/1.0';
   }

   /**
    * Prepare the Request with method, URI, and optional headers/body.
    *
    * @param string $method HTTP token method (standard or extension).
    * @param string $URI Origin-form path/query, or `*` with OPTIONS.
    * @param array<string,string|array<int,string>> $headers Additional headers to set.
    * @param mixed $body Request body (string, array for JSON, or null).
    *
    * @return self
    * @throws InvalidArgumentException When method, URI, protocol or any header entry is invalid.
    */
   public function __invoke (
      string $method = 'GET',
      string $URI = '/',
      #[SensitiveParameter] array $headers = [],
      #[SensitiveParameter] mixed $body = null
   ): self
   {
      // ? Reject atomically: invalid request-line values must not change the
      //   Request, invalidate a valid memo or reach either transport encoder.
      if (self::check($method, $URI, $this->protocol) === false) {
         throw new InvalidArgumentException('Invalid HTTP client request-line.');
      }

      // @ Validate and apply all header entries atomically in a single pass
      if ($headers !== []) {
         $this->Header->apply($headers);
      }

      // ! Any of method, URI, headers or body may change here, so whatever was
      //   encoded from this Request before no longer describes it
      $this->encoded = null;

      $this->method = $method;
      $this->URI = $URI;

      // @ Set body
      if ($body !== null) {
         if (is_string($body)) {
            $this->Body->encode($body);
            if ($this->Header->get('Content-Type') === null) {
               $this->Header->set('Content-Type', 'text/plain');
            }
         }
         else if (is_array($body)) {
            $this->Body->encode($body, 'json');
            if ($this->Header->get('Content-Type') === null) {
               $this->Header->set('Content-Type', 'application/json');
            }
         }

         $this->Header->set('Content-Length', (string) $this->Body->length);
      }

      return $this;
   }

   /**
    * Reset request state for reuse.
    *
    * @return void
    */
   public function reset (): void
   {
      $this->Header = new Header;
      $this->Body = new Body;

      $this->method = 'GET';
      $this->URI = '/';

      // | Transport
      $this->Response->reset();
      $this->Decoder = new Decoder_;
      $this->Stream = null;
      $this->cancelled = false;
      $this->headBytes = 0;

      // * Metadata
      $this->pendingBuffer = '';
      $this->connectionState = 'idle';
      $this->completed = false;
      $this->bytesReceived = 0;
      $this->interims = 0;
      // | Encoder
      $this->encoded = null;
      $this->encodedHost = null;
      $this->encodedPort = null;
      // | Redirect
      $this->redirectCount = 0;
      $this->redirectCode = 0;
      $this->redirectSame = true;
      $this->tainted = false;
      $this->originHost = '';
      $this->originPort = 0;
      $this->originSecure = false;
      $this->originalMethod = '';
      $this->originalBody = '';
      $this->redirectTarget = null;
      // | Timeout
      $this->sentAt = 0.0;
      $this->timers = [];
      // | Origin
      $this->origin = 0;
      // | Pool
      $this->reused = false;
      $this->replayed = false;
      // | Retry
      $this->retryCount = 0;
      $this->retryStartedAt = 0.0;
   }

   /**
    * Drop the payload: the body and every field that describes it (`PAYLOAD`,
    * under any spelling) — used when a redirect changes the method to GET.
    * Every other header stays: a 303 back to the same origin keeps the
    * caller's `Authorization`, `Accept` and custom fields (HCLI-13).
    *
    * @return void
    */
   public function clear (): void
   {
      $this->encoded = null;

      // @ Remove every payload-describing field regardless of spelling
      foreach (self::PAYLOAD as $name) {
         $this->Header->remove($name);
      }
      $this->Body = new Body;
   }
}
