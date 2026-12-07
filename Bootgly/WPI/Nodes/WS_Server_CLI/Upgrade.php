<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\WS_Server_CLI;


use function getmypid;
use function is_array;
use function is_string;
use function max;
use function preg_match;
use function str_contains;
use function strtolower;
use Closure;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ACI\Logs\Logger;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Protocol;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders\Decoder_Framing;
use Bootgly\WPI\Nodes\WS_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session\Policy;


/**
 * A WebSocket endpoint an `HTTP_Server_CLI` route upgrades to, on the HTTP
 * server's own port: `$Response->upgrade($Upgrade)`.
 *
 * Build it once, at the top level of the route file (before the workers fork),
 * register its handlers with `on()`, and capture it in the route closure:
 *
 * ```php
 * $Echo = new Upgrade(anonymous: true);
 * $Echo->on(Events::MessageReceived, fn (Session $Session, Message $Message) => $Message->payload);
 *
 * yield $Router->route('/ws', fn (Request $Request, Response $Response) => $Response->upgrade($Echo), GET);
 * ```
 *
 * Secure by default:
 *
 * - **Origin** — a browser handshake is accepted only from the server's own
 *   origin (the `Origin` authority equals the request's `Host`); `origins`
 *   adds the cross-origin pages allowed to connect. A handshake without an
 *   `Origin` (a non-browser client) passes; the opaque origin `null` is
 *   always refused.
 * - **Identity** — the route's middlewares (or the route closure, setting
 *   `$Request->identity`) must have authenticated the request; an
 *   unauthenticated handshake is refused with `403` unless the endpoint is
 *   built with `anonymous: true`.
 *
 * Each endpoint keeps its own limits and handlers (a `Session\Policy`): two
 * endpoints of one server never share them, nor do they share the dedicated
 * `WS_Server_CLI`'s.
 *
 * With more than one worker, the HTTP node builds a cross-worker bus for the
 * endpoints before the fork, and each worker joins it (`Relay`): a broadcast
 * reaches a room's members on every worker. When no endpoint is built before
 * the fork (each one inside a route's closure), the worker joins no bus — the
 * first endpoint that finds it says so once per worker (a closure builds a new
 * one per request).
 */
class Upgrade implements Protocol
{
   // * Config
   // # Access
   /** Whether a handshake the route left unauthenticated is accepted. */
   public private(set) bool $anonymous;
   /**
    * The cross-origin pages allowed to connect besides the server's own
    * origin, as serialized origins (`https://app.example.com:8443`), lowercase
    * and with their default port made explicit; `['*']` allows every origin
    * but `null`.
    *
    * @var array<int,string>
    */
   public private(set) array $origins;
   // # Limits
   /** Seconds between heartbeat pings sent to an idle peer (`0` disables them). */
   public private(set) int $heartbeatInterval;
   /**
    * Seconds of inbound silence before a session is closed, when the heartbeat
    * is off (`heartbeatInterval` `0`); `null` keeps it off.
    */
   public private(set) null|int $idleTimeout;
   /** Maximum size, in bytes, of a single inbound frame — close `1009` past it. */
   public private(set) int $maxFrameSize;
   /** Maximum size, in bytes, of a reassembled inbound message — close `1009` past it. */
   public private(set) int $maxMessageSize;
   /** Seconds an unfinished inbound message may stay held — close `1008` past it. */
   public private(set) int $maxMessageWallTime;
   // # Negotiation
   /** @var array<string> Supported subprotocols, in preference order. */
   public private(set) array $subprotocols;
   /** Whether per-message deflate (RFC 7692) is negotiated. */
   public private(set) bool $compression;

   // * Data
   /** @var array<string,Closure> The handlers `on()` registered, by event value. */
   protected array $Handlers = [];

   // * Metadata
   /** The limits and handlers every session this endpoint opens carries. */
   public private(set) Policy $Policy;
   private static null|Logger $Logger = null;
   private static null|Encoder_ $Encoder = null;
   /**
    * @var array<string,int> The worker (`getmypid()`) that already logged each
    *      kind of warning: a fact of the worker, never of one endpoint — a
    *      route that builds its endpoint per request logs each kind once too.
    */
   private static array $warned = [];


   /**
    * @param bool $anonymous Accept a handshake the route left unauthenticated.
    * @param array<string> $origins Cross-origin pages allowed to connect, as
    *        serialized origins (`scheme://host[:port]`, an ASCII host — an IDN
    *        in punycode —, no wildcard, path, trailing slash or userinfo), or
    *        `['*']` alone for every origin but `null`.
    * @param int $heartbeatInterval Seconds between heartbeat pings (`0` disables them).
    * @param null|int $idleTimeout Seconds of inbound silence before closing, when
    *        `$heartbeatInterval` is `0`; `null` keeps it off. With the heartbeat on, a
    *        peer that answers pings is never closed as idle (one that misses a pong is).
    * @param int $maxFrameSize Maximum inbound frame size, in bytes.
    * @param int $maxMessageSize Maximum inbound message size, in bytes.
    * @param int $maxMessageWallTime Seconds an unfinished inbound message may stay held.
    * @param array<string> $subprotocols Supported subprotocols, in preference order.
    * @param bool $compression Negotiate per-message deflate (RFC 7692).
    *
    * @throws InvalidArgumentException When an `origins` entry is not a serialized origin.
    */
   public function __construct (
      bool $anonymous = false,
      array $origins = [],
      int $heartbeatInterval = Configs::HEARTBEAT_INTERVAL,
      null|int $idleTimeout = null,
      int $maxFrameSize = Configs::MAX_FRAME_SIZE,
      int $maxMessageSize = Configs::MAX_MESSAGE_SIZE,
      int $maxMessageWallTime = Configs::MAX_MESSAGE_WALL_TIME,
      array $subprotocols = [],
      bool $compression = true
   )
   {
      // * Config
      // # Access
      $this->anonymous = $anonymous;
      $this->origins = self::validate($origins);
      // # Limits
      $this->heartbeatInterval = $heartbeatInterval;
      $this->idleTimeout = $idleTimeout;
      $this->maxFrameSize = $maxFrameSize;
      $this->maxMessageSize = $maxMessageSize;
      $this->maxMessageWallTime = $maxMessageWallTime;
      // # Negotiation
      $this->subprotocols = $subprotocols;
      $this->compression = $compression;

      // * Metadata
      $this->build();

      // @ Register the protocol with the HTTP node: one entry per endpoint
      //   class, sized for the largest message any endpoint accepts. Each
      //   worker joins the endpoints' cross-worker bus, and leaves it when it
      //   drains for a recycle
      $limit = $maxMessageSize + $maxFrameSize;
      $Entry = HTTP_Server_CLI::$Upgrades[self::class] ?? null;
      if ($Entry === null) {
         HTTP_Server_CLI::$Upgrades[self::class] = [
            'wire' => static function (array $buses, int $index, int $workers): void {
               Relay::wire($buses, $index, $workers);
            },
            'detach' => static function (): void {
               Relay::detach();
            },
            'limit' => $limit,
         ];
      }
      else {
         HTTP_Server_CLI::$Upgrades[self::class]['limit'] = max($Entry['limit'], $limit);
      }
   }

   /**
    * Register a session handler of this endpoint.
    *
    * Accepts `Events::Connected` (`fn (Session $Session): void`, run once the
    * session is established — it must not suspend), `Events::MessageReceived`
    * (`fn (Session $Session, Message $Message): null|string`, whose string
    * return is sent back as one message) and `Events::Disconnected`
    * (`fn (Session $Session): void`, run once when an established session
    * ends, never before its Connected handler has returned — and never for
    * one whose `101` could not be written, which gets no Connected either).
    * The handlers apply to the sessions the endpoint opens
    * from then on.
    *
    * @throws InvalidArgumentException On any other event (the handshake is
    *         the route's: its middlewares authenticate it), or on an event
    *         already registered.
    */
   public function on (Events $Event, Closure $Handler): self
   {
      // ?
      if (
         $Event !== Events::Connected
         && $Event !== Events::MessageReceived
         && $Event !== Events::Disconnected
      ) {
         throw new InvalidArgumentException(
            "The event '{$Event->value}' is not a WebSocket endpoint event: register Connected, MessageReceived or Disconnected (the route's middlewares authenticate the handshake)."
         );
      }
      if (isSet($this->Handlers[$Event->value])) {
         throw new InvalidArgumentException("The event '{$Event->value}' is already registered.");
      }

      // @
      $this->Handlers[$Event->value] = $Handler;
      $this->build();

      // :
      return $this;
   }

   /**
    * Decide whether `$Request` may upgrade to a WebSocket on this endpoint,
    * with no effect on the connection.
    *
    * In order: a malformed handshake answers `400` (`426` for an unsupported
    * version), a `Connection: close` one `400`, one carrying `Expect` `417`, a
    * refused `Origin` `403`, an unauthenticated one `403` (unless the endpoint
    * is `anonymous`); otherwise `101`, with the accept key, the subprotocol and
    * the extensions in `$fields`.
    *
    * @param array<string,mixed> $fields
    * @param-out array<string,mixed> $fields
    */
   public function negotiate (Request $Request, array &$fields): int
   {
      $fields = [];
      /** @var array<string,mixed> $headers */
      $headers = $Request->headers;

      // ? A well-formed RFC 6455 handshake
      $code = Handshake::validate($Request->method, $Request->protocol, $headers);
      if ($code !== null) {
         if ($code === 426) {
            $fields = ['Sec-WebSocket-Version' => '13'];
         }

         return $code;
      }
      // ? A client that asks to close cannot keep the connection it upgrades
      if (Handshake::check((string) $Request->Header->get('Connection'), 'close')) {
         return 400;
      }
      // ? A handshake waits for no continuation
      if (isSet($headers['expect'])) {
         return 417;
      }
      // ? Cross-Site WebSocket Hijacking: a browser page of another origin
      if ($this->admit($Request, $headers['origin'] ?? null) === false) {
         return 403;
      }
      // ? An identity, unless the endpoint is anonymous
      if ($this->anonymous === false && $Request->identity === null) {
         $this->warn(
            'identity',
            "Refused a WebSocket upgrade with 403: the route left the request unauthenticated. Authenticate it with the route's middlewares, or build the Upgrade with `anonymous: true`."
         );

         return 403;
      }

      // @ Accept
      $fields = [
         'accept' => Handshake::accept(Handshake::read($headers, 'sec-websocket-key')),
         'subprotocol' => Handshake::negotiate(
            Handshake::read($headers, 'sec-websocket-protocol'),
            $this->subprotocols
         ),
         'extensions' => Handshake::resolve(
            Handshake::read($headers, 'sec-websocket-extensions'),
            $this->compression
         ),
      ];

      // :
      return 101;
   }

   /**
    * Answer the `101` and turn the connection into a WebSocket session of
    * this endpoint: the session's frame decoder and encoder take the
    * connection over, and its supervisor replaces the HTTP idle timer.
    *
    * @param array<string,mixed> $fields What `negotiate()` returned with `101`.
    * @param string $extra The `Set-Cookie` lines the response's head would carry
    *        (queued, set as a field, prepared or preset), each ending in CRLF.
    */
   public function upgrade (
      Connection $Connection,
      Request $Request,
      #[SensitiveParameter] array $fields,
      #[SensitiveParameter] string $extra
   ): void
   {
      // !
      $accept = $fields['accept'] ?? '';
      $subprotocol = $fields['subprotocol'] ?? '';
      $extensions = $fields['extensions'] ?? [];
      if (is_string($accept) === false || is_string($subprotocol) === false || is_array($extensions) === false) {
         throw new InvalidArgumentException('The upgrade fields are not the ones negotiate() returned with 101.');
      }
      /** @var array<string,mixed> $extensions */

      // ? A message handler, or the session echoes nothing
      if (isSet($this->Handlers[Events::MessageReceived->value]) === false) {
         $this->warn(
            'handler',
            'A WebSocket endpoint upgraded a connection with no MessageReceived handler: its messages are dropped.'
         );
      }

      // ? More than one worker and no bus joined here: the endpoint was built
      //   after the fork (or the master could not build the bus) — once per
      //   worker, as a closure builds a new endpoint for every request
      if (HTTP_Server_CLI::$siblings > 0 && Relay::$Instance === null) {
         $this->warn(
            'relay',
            'A WebSocket endpoint upgraded a connection in a worker that joined no cross-worker bus: its broadcasts reach only this worker\'s sessions. Build the endpoint at the top level of the route file, before the workers fork.'
         );
      }

      // @ The frame decoder, shared and stateless (an HTTP process never built it)
      Decoders::$Framing ??= new Decoder_Framing;

      // @ The session, with the identity the route authenticated
      $Session = new Session($Connection, $this->Policy);
      $Session->subprotocol = $subprotocol;
      $identity = $Request->identity;
      if ($identity !== null) {
         $Session->identity = $identity;
         $Session->claims = $Request->claims;
         $Session->tokenHeaders = $Request->tokenHeaders;
      }
      if ($extensions !== []) {
         $Session->compress($extensions);
      }

      // @ Hand the connection over: the next bytes are WebSocket frames
      $Connection->decoded = $Session;
      $Connection->Decoder = Decoders::$Framing;
      $Connection->Encoder = self::$Encoder ??= new Encoder_;

      // @ Answer the handshake, then establish (a Connected handler's frames
      //   follow the 101 on the wire)
      $Session->deliver(
         Handshake::build($accept, $subprotocol, Handshake::extend($extensions), $extra)
      );
      $Session->establish();
   }

   /**
    * Rebuild the Policy the next sessions carry.
    */
   private function build (): void
   {
      $this->Policy = new Policy(
         heartbeatInterval: $this->heartbeatInterval,
         idleTimeout: $this->idleTimeout,
         maxFrameSize: $this->maxFrameSize,
         maxMessageSize: $this->maxMessageSize,
         maxMessageWallTime: $this->maxMessageWallTime,
         Handler: $this->Handlers[Events::MessageReceived->value] ?? null,
         Connected: $this->Handlers[Events::Connected->value] ?? null,
         Disconnected: $this->Handlers[Events::Disconnected->value] ?? null
      );
   }

   /**
    * Whether the handshake's `Origin` may connect: absent (a non-browser
    * client), the server's own origin, or one of `$origins`; never `null`.
    */
   private function admit (Request $Request, mixed $origin): bool
   {
      // ? No Origin: not a browser page
      if ($origin === null) {
         return true;
      }
      // ? A repeated Origin is no origin at all
      if (is_string($origin) === false) {
         return false;
      }
      // ? The opaque origin (a sandboxed frame, a file, a redirect chain)
      if ($origin === 'null') {
         return false;
      }

      $Parts = self::parse($origin);
      if ($Parts === null) {
         return false;
      }
      [$scheme, $host, $port] = $Parts;

      // ? An allowed cross-origin page
      if ($this->origins === ['*']) {
         return true;
      }
      $serialized = self::serialize($scheme, $host, $port);
      foreach ($this->origins as $allowed) {
         if ($allowed === $serialized) {
            return true;
         }
      }

      // ? Same origin: the Origin authority is the request's Host. The scheme
      //   is ignored on plaintext (a proxy may terminate TLS before it); a
      //   TLS request refuses a plaintext page.
      if ($Request->secure && $scheme !== 'https') {
         return false;
      }
      if (preg_match('/^(\[[0-9a-f:.]+\]|[^:\[\]\/\s]+)(?::(\d{1,5}))?$/', strtolower($Request->host), $Host) !== 1) {
         return false;
      }
      $authority = isSet($Host[2])
         ? (int) $Host[2]
         : self::locate($scheme);

      // :
      return $Host[1] === $host && $authority !== 0 && $authority === $port;
   }

   /**
    * Split a serialized origin into its lowercase scheme, host and port (the
    * scheme's default when absent; `0` when the scheme has none).
    *
    * @param bool $strict Read a configured entry: its host must be ASCII
    *        letters, digits, hyphens and underscores in dot-separated labels
    *        that neither start nor end with a hyphen, or a bracketed IPv6
    *        address. Without it (an incoming `Origin`), any host a browser may
    *        send passes; one that is not matches no listed entry, and an
    *        `['*']` endpoint admits it like any other origin.
    *
    * @return null|array{string,string,int} `null` when `$origin` is not a
    *         serialized origin (a path, a trailing slash, userinfo, a query,
    *         or a host the mode refuses).
    */
   private static function parse (string $origin, bool $strict = false): null|array
   {
      // ?
      $matched = preg_match(
         $strict
            ? '/^([a-z][a-z0-9+.\-]*):\/\/(\[[0-9a-f:.]+\]|[a-z0-9_](?:[a-z0-9_\-]*[a-z0-9_])?(?:\.[a-z0-9_](?:[a-z0-9_\-]*[a-z0-9_])?)*\.?)(?::(\d{1,5}))?$/'
            : '/^([a-z][a-z0-9+.\-]*):\/\/(\[[0-9a-f:.]+\]|[^\/?#@:\[\]\s]+)(?::(\d{1,5}))?$/',
         strtolower($origin),
         $Parts
      );
      if ($matched !== 1) {
         return null;
      }

      // !
      $scheme = $Parts[1];
      $host = $Parts[2];
      $port = isSet($Parts[3])
         ? (int) $Parts[3]
         : self::locate($scheme);
      if (isSet($Parts[3]) && ($port < 1 || $port > 65535)) {
         return null;
      }

      // :
      return [$scheme, $host, $port];
   }

   /**
    * The default port of an origin scheme, or `0` when it has none.
    */
   private static function locate (string $scheme): int
   {
      return match ($scheme) {
         'http' => 80,
         'https' => 443,
         default => 0,
      };
   }

   /**
    * Serialize an origin with its port made explicit.
    */
   private static function serialize (string $scheme, string $host, int $port): string
   {
      // :
      return $port === 0
         ? "{$scheme}://{$host}"
         : "{$scheme}://{$host}:{$port}";
   }

   /**
    * Normalize the configured cross-origin list.
    *
    * @param array<mixed> $origins
    *
    * @return array<int,string>
    *
    * @throws InvalidArgumentException On an entry that is not a serialized origin.
    */
   private static function validate (array $origins): array
   {
      // ? Every origin, alone
      if ($origins === ['*']) {
         return ['*'];
      }

      // @@
      $normalized = [];
      foreach ($origins as $origin) {
         if (is_string($origin) === false) {
            throw new InvalidArgumentException('An Upgrade origin must be a string.');
         }
         if ($origin === '*') {
            throw new InvalidArgumentException("The Upgrade origin '*' must be the only entry.");
         }
         if (strtolower($origin) === 'null') {
            throw new InvalidArgumentException("The opaque origin 'null' is always refused: it cannot be allowed.");
         }
         if (str_contains($origin, '*')) {
            throw new InvalidArgumentException(
               "The Upgrade origin '{$origin}' has a wildcard: list each origin (scheme://host[:port]); only ['*'] alone allows every origin."
            );
         }
         if (preg_match('/[\x00-\x20\x7f]/', $origin) === 1) {
            throw new InvalidArgumentException(
               "The Upgrade origin '{$origin}' has whitespace or a control character: write scheme://host[:port] alone."
            );
         }
         if (preg_match('/[\x80-\xff]/', $origin) === 1) {
            throw new InvalidArgumentException(
               "The Upgrade origin '{$origin}' is not ASCII: write its host as a browser sends it (an IDN in punycode, xn--…)."
            );
         }

         $Parts = self::parse($origin, strict: true);
         if ($Parts === null) {
            throw new InvalidArgumentException(
               "The Upgrade origin '{$origin}' is not a serialized origin: write scheme://host[:port], with no path, trailing slash or userinfo."
            );
         }

         $normalized[] = self::serialize(...$Parts);
      }

      // :
      return $normalized;
   }

   /**
    * Log a warning once per worker and kind, whatever endpoint meets it.
    */
   private function warn (string $kind, string $message): void
   {
      // ?
      $process = (int) getmypid();
      if ((self::$warned[$kind] ?? 0) === $process) {
         return;
      }
      self::$warned[$kind] = $process;

      // @
      self::$Logger ??= new Logger(channel: 'WS.Upgrade', global: true);
      self::$Logger->log(warning: "@\\;{$message}@\\;");
   }
}
