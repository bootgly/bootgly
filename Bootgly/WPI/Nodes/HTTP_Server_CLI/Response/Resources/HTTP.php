<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources;


use BackedEnum;
use Closure;
use Fiber;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

use Bootgly\WPI\Event;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Eviction;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Evictions;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resource\Scheduling;


/**
 * HTTP response resource for awaiting outbound HTTP calls on the worker reactor.
 *
 * Wraps one native `HTTP_Client_CLI` embedded on the server reactor: every
 * wait parks the deferred Fiber instead of pumping a private event loop, so
 * the worker keeps serving its other connections while the upstream answers.
 *
 * The dial parks too: the host name's lookup (through `DNS_Client_CLI`),
 * opening the connection and the TLS handshake suspend the deferred Fiber
 * between readiness slices, so a slow nameserver or an unreachable upstream
 * costs the worker nothing but a query and the dialing socket. All three are
 * bounded by `connectTimeout` alone — `timeout` arms only the response
 * window, after the connection is up. Every deferral dials afresh — no upstream connection
 * is reused across requests.
 *
 * Redirects are pinned to the configured upstream: a hop that changes the
 * scheme, host or port fails with code 0 `'Redirect Refused'` — an upstream
 * cannot bounce the worker's requests (and their API keys) to an internal
 * service. A factory that trusts other destinations replaces the policy:
 * `$HTTP->Client->Redirection = null` (follow any http(s) target) or its own
 * `Closure(string $host, int $port, bool $secure): bool`. Inside `batch()` a
 * same-origin hop that needs another connection comes back as the final 3xx:
 * batches never re-dial.
 *
 * Register it once and call it from `defer()`:
 *
 * ```php
 * $HTTP_Server_CLI->configure(new HTTP_Server_CLI\Response\Configs(Resources: [
 *    'Upstream' => static fn (object $Context): HTTP => new HTTP(host: 'api.example.com', secure: [])
 * ]));
 *
 * $Response->defer(function (Response $Response) {
 *    $Upstream = $Response->Upstream->request(method: 'GET', URI: '/users/1');
 *    $Response->JSON->send(['code' => $Upstream->code]);
 * });
 * ```
 */
class HTTP extends Resource implements Scheduling
{
   // * Config
   // ...

   // * Data
   /**
    * The embedded client — knob surface only.
    *
    * Every knob not covered by the constructor (`retryOn`, `retryDelay`,
    * `allowInsecureRedirect`, `Redirection`, `crossOriginHeaders`, ...) is set
    * here — `Redirection` comes pinned to the upstream origin. Never send
    * through it: only `on()`, `forget()`, `request()`, `cancel()`, `batch()`
    * and `drain()` claim the deferred context, and only that claim releases
    * the client when the deferral settles.
    */
   public private(set) HTTP_Client_CLI $Client;

   // * Metadata
   // ! The deferred context that owns this resource for one generation. A
   //   definition-backed instance is rebuilt per defer(), but a plain capture
   //   (or a mount() without a definition) can carry the same object across
   //   contexts — and a parked drain answers only the Fiber that parked it.
   /** @var null|Fiber<mixed,mixed,mixed,mixed> */
   private null|Fiber $Fiber = null;
   // ! Whether a bridge was refused while a context owned this resource: the
   //   refused context would park on a wait that is not its own
   private bool $stale = false;
   // ! Whether this resource was used while an Eviction was postponed inside
   //   an Announcements listener: once that Eviction is delivered (here or by
   //   another wait), abort any unfinished listener batch before reuse in finally
   private bool $postponed = false;


   /**
    * @param string $host Upstream host.
    * @param null|int $port Upstream port (null = 80, or 443 when `secure` is set).
    * @param array<string,mixed>|null $secure TLS stream context options (`[]` enables TLS with the defaults).
    * @param array<string,int>|null $pool Connection pool bounds inside one deferral: `['min' => N, 'max' => N]`.
    * @param int|float $timeout Response timeout in seconds (0 = no timeout).
    * @param int|float $connectTimeout Connection timeout in seconds, per dial attempt — it alone bounds the name's lookup, the dial AND the TLS handshake (0 = no timeout: a peer that accepts TCP but never negotiates keeps the deferred Fiber and its socket parked until the deferral's own generation is cancelled).
    * @param int $maxRedirects Maximum redirects to follow, within the upstream origin (0 = disabled).
    * @param int $maxRetries Maximum retries on connection/timeout failure (0 = disabled).
    * @param null|bool $enableHTTP2 HTTP/2 negotiation (null = ALPN when secure; true = also h2c; false = never).
    * @param null|int $maxResponseBytes Maximum raw response bytes per request (null = the client's default, 16 MiB;
    *   0 = unbounded) — past it the handler gets code 0 `'Response Too Large'`.
    * @param int|float $idleTimeout Idle peer timeout in seconds while awaiting progress (`0` = disabled).
    * @param null|Guard $Guard Optional outbound SSRF & per-hop redirect guard (`null` = disabled).
    *
    * @throws RuntimeException When constructed outside the HTTP server reactor.
    * @throws InvalidArgumentException When `$idleTimeout` is negative or non-finite.
    */
   public function __construct (
      string $host,
      null|int $port = null,
      #[SensitiveParameter] null|array $secure = null,
      null|array $pool = null,
      int|float $timeout = 30,
      int|float $connectTimeout = 30,
      int $maxRedirects = 10,
      int $maxRetries = 0,
      null|bool $enableHTTP2 = null,
      null|int $maxResponseBytes = null,
      int|float $idleTimeout = 0,
      null|Guard $Guard = null
   )
   {
      parent::__construct();

      // ? The client parks on the worker reactor — outside a server there is
      //   nothing to park on
      if (isSet(TCP_Server_CLI::$Event) === false) {
         throw new RuntimeException('HTTP response resource requires the HTTP server reactor — construct it from a Response\Configs(Resources:) factory.');
      }

      // * Data
      // ! One fresh client per instance, never a prototype clone: a shallow
      //   copy would share its pool, connection registry and hook closures
      //   across deferrals
      $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
      $Client->react(TCP_Server_CLI::$Event);
      $Client->configure(new HTTP_Client_CLI\Configs(
         host: $host,
         port: $port ?? ($secure === null ? 80 : 443),
         secure: $secure,
         pool: $pool,
         enableHTTP2: $enableHTTP2
      ));
      $Client->timeout = $timeout;
      $Client->connectTimeout = $connectTimeout;
      $Client->idleTimeout = $idleTimeout;
      $Client->maxRedirects = $maxRedirects;
      $Client->maxRetries = $maxRetries;
      if ($maxResponseBytes !== null) {
         $Client->maxResponseBytes = $maxResponseBytes;
      }
      $Client->Guard = $Guard;
      // ! Redirects stay on the upstream this resource was built for: a hop
      //   anywhere else is refused (code 0, 'Redirect Refused') unless the
      //   factory sets `$Client->Redirection` to another policy, or null
      $Client->pin();

      $this->Client = $Client;
   }

   /**
    * Bind the response wait bridge.
    *
    * A carried instance is re-attached by every Response clone (`defer()`
    * forks the resources of the clone it works on), so a bridge is only
    * accepted while no deferred context owns this resource.
    */
   public function schedule (Closure $Wait): static
   {
      // ? The owner parks on the bridge it claimed under: swapping it from a
      //   clone's attach would hand its next episode a wait that never
      //   suspends (tripwire, scrap, a fabricated code 0). The refused context
      //   is told so at its first claim instead
      if ($this->Fiber !== null) {
         $this->stale = true;

         return $this;
      }

      $this->stale = false;
      $this->Client->schedule($Wait);

      return $this;
   }

   /**
    * Register a per-request streaming event handler (`HTTP_Client_CLI\Request\Events::Receive`
    * or `Send`) on the embedded client.
    *
    * Passing `$key = null` registers a one-shot handler consumed by the next
    * keyless `request()`; passing a non-empty `$key` registers a reusable named
    * handler bound via `request(..., key: $key)` and removable via `forget()`.
    *
    * @param Event&BackedEnum $Event Must be a `HTTP_Client_CLI\Request\Events` case.
    * @param Closure $Callback Handler closure (`(string, Response): mixed` for `Receive`, `(int): (null|string)` for `Send`).
    * @param null|string $key Named handler key, or `null` for one-shot use.
    *
    * @return static
    * @throws LogicException When called outside a live deferred context, while another context owns this resource, or on client-level events.
    * @throws InvalidArgumentException On an unsupported event or empty string key.
    */
   public function on (
      Event & BackedEnum $Event,
      Closure $Callback,
      null|string $key = null
   ): static
   {
      $this->own();
      $this->Client->on($Event, $Callback, $key);

      return $this;
   }

   /**
    * Remove registered per-request streaming event handler(s) from the embedded client.
    *
    * @param null|(Event&BackedEnum) $Event Specific `Request\Events` case, or `null` for all events of the key.
    * @param null|string $key Named handler key, or `null` for pending one-shot handlers.
    *
    * @return static
    * @throws LogicException When called outside a live deferred context or while another context owns this resource.
    * @throws InvalidArgumentException On an unsupported event or empty string key.
    */
   public function forget (
      null|(Event & BackedEnum) $Event = null,
      null|string $key = null
   ): static
   {
      $this->own();
      $this->Client->forget($Event, $key);

      return $this;
   }

   /**
    * Send one HTTP request through the embedded client.
    *
    * Outside `batch()` the deferred Fiber parks until the response completes.
    * Inside it the returned Response is filled later, by `drain()`.
    *
    * Passing a `Generator` in `$body` streams request body chunks incrementally;
    * registering `HTTP_Client_CLI\Request\Events::Receive` / `Send` via `on()`
    * streams response chunks and/or credit-aware full-duplex request chunks on
    * the deferred Fiber (one-shot when `$key === null`, or reusable via `$key`).
    *
    * @param string $method HTTP method.
    * @param string $URI Request URI.
    * @param array<string,string|array<int,string>> $headers Additional headers.
    * @param mixed $body Request body (`string`, `array` for JSON, `Generator` for streamed upload, or `null`).
    * @param null|string $key Optional named streaming handler key registered via `on()`.
    *
    * @return Response The upstream response (the client's `Request\Response`).
    * @throws LogicException When called outside a live deferred context, re-entered from a streaming callback, or while another context owns this resource.
    * @throws InvalidArgumentException When method, URI, key, body/Send conflict, or framing headers are invalid.
    */
   public function request (
      string $method = 'GET',
      string $URI = '/',
      #[SensitiveParameter] array $headers = [],
      #[SensitiveParameter] mixed $body = null,
      null|string $key = null
   ): Response
   {
      $this->own();

      try {
         $Response = $this->Client->request(
            $method,
            $URI,
            $headers,
            $body,
            $key
         );
      }
      catch (Throwable $Throwable) {
         if ($Throwable instanceof Eviction) {
            $this->Client->dispose();
         }

         throw $Throwable;
      }

      // ? Event-driven mode is barred under reactor adoption — request()
      //   always yields the Response here
      if ($Response instanceof Response === false) {
         throw new LogicException('HTTP response resource client left synchronous mode.');
      }

      return $Response;
   }

   /**
    * Cancel one active upstream call without disturbing sibling calls.
    *
    * On HTTP/2, sends `RST_STREAM(CANCEL)` keeping the connection and its
    * connection-level flow-control window whole. On HTTP/1.1, closes only
    * that call's connection.
    *
    * @param Response $Response The Response returned by `request()`.
    *
    * @return bool `true` when the call was active and cancelled; `false` if already settled or unknown.
    * @throws LogicException When called outside a live deferred context, or while another one owns this resource.
    */
   public function cancel (Response $Response): bool
   {
      $this->own();

      // :
      return $this->Client->cancel($Response);
   }

   /**
    * Enter batch mode: subsequent `request()` calls are dispatched
    * concurrently and settled together by `drain()`.
    *
    * @throws LogicException When called outside a live deferred context, or while another one owns this resource.
    */
   public function batch (): static
   {
      $this->own();
      $this->Client->batch();

      return $this;
   }

   /**
    * Park the deferred Fiber until every batched request completes.
    *
    * @throws LogicException When called outside a live deferred context, or while another one owns this resource.
    */
   public function drain (): static
   {
      $this->own();

      try {
         $this->Client->drain();
      }
      catch (Throwable $Throwable) {
         if ($Throwable instanceof Eviction) {
            $this->Client->dispose();
         }

         throw $Throwable;
      }

      return $this;
   }

   /**
    * Advance pending upstream I/O and streaming callbacks without leaving batch mode.
    *
    * @param null|Closure():bool $Until Optional wake predicate evaluated on the deferred Fiber.
    * @param null|int $deadlineNs Optional monotonic `hrtime(true)` deadline in nanoseconds.
    *
    * @return bool `true` when `$Until` became true; `false` when quiescent or deadline expired.
    * @throws LogicException When called outside a live deferred context, re-entered from a streaming callback, or while another context owns this resource.
    */
   public function step (null|Closure $Until = null, null|int $deadlineNs = null): bool
   {
      $this->own();

      try {
         return $this->Client->step($Until, $deadlineNs);
      }
      catch (Throwable $Throwable) {
         if ($Throwable instanceof Eviction) {
            $this->Client->dispose();
         }

         throw $Throwable;
      }
   }

   /**
    * Wake and immediately pump outbound `$Source` bytes for an active streaming request.
    *
    * @param Response $Response The Response returned by `request()`.
    *
    * @return bool `true` when the request is active with an open `$Source`; `false` otherwise.
    * @throws LogicException When called outside a live deferred context, re-entered from a streaming callback, or while another context owns this resource.
    */
   public function push (Response $Response): bool
   {
      $this->own();

      try {
         return $this->Client->push($Response);
      }
      catch (Throwable $Throwable) {
         if ($Throwable instanceof Eviction) {
            $this->Client->dispose();
         }

         throw $Throwable;
      }
   }

   /**
    * Acknowledge consumed HTTP/2 inbound stream bytes and unpause per-stream
    * `$Sink` delivery after `$Sink` returned `0` (backpressure credit).
    *
    * @param Response $Response The Response returned by `request()`.
    * @param int $bytes Consumed bytes to credit back to the HTTP/2 stream receive window (`0` = all deferred bytes, `> 0` = explicit byte count).
    *
    * @return bool `true` when the request is active and credited/resumed; `false` otherwise.
    * @throws InvalidArgumentException When `$bytes` is negative.
    * @throws LogicException When called outside a live deferred context, re-entered from a streaming callback, or while another context owns this resource.
    */
   public function credit (Response $Response, int $bytes = 0): bool
   {
      $this->own();

      try {
         return $this->Client->credit($Response, $bytes);
      }
      catch (Throwable $Throwable) {
         if ($Throwable instanceof Eviction) {
            $this->Client->dispose();
         }

         throw $Throwable;
      }
   }

   /**
    * Claim this resource for the running deferred context.
    */
   private function own (): void
   {
      $Fiber = Fiber::getCurrent();

      // ? A parked wait needs a deferred Fiber to park
      if ($Fiber === null) {
         throw new LogicException('HTTP response resource must be used inside a live deferred context — call it from defer(), before handing off to SSE or a nested defer().');
      }

      // ? Deliver any postponed Eviction before dispatching outbound HTTP I/O;
      //   if this context opened a batch inside a DB listener while Eviction
      //   was postponed and that Eviction has now been delivered (here or by
      //   another resource/wait), abort the unfinished batch so `finally` sees
      //   a clean client instead of a poisoned batch queue.
      if (Evictions::$pending > 0) {
         try {
            $postponed = Evictions::check($Fiber);
         }
         catch (Eviction $Eviction) {
            if ($this->Fiber === $Fiber) {
               $this->postponed = false;
               $this->Client->dispose();
            }

            throw $Eviction;
         }

         if ($postponed) {
            $this->postponed = true;
         }
         else if ($this->postponed && $this->Fiber === $Fiber) {
            $this->postponed = false;
            $this->Client->dispose();
         }
      }
      else if ($this->postponed && $this->Fiber === $Fiber) {
         $this->postponed = false;
         $this->Client->dispose();
      }

      // ?: Already claimed by this context
      if ($this->Fiber === $Fiber) {
         return;
      }

      // ? One context at a time: another Fiber's parked drain would answer
      //   this one's requests, or none at all
      if ($this->Fiber !== null) {
         throw new LogicException('HTTP response resource is owned by another deferred context.');
      }

      // ? A context whose attach was refused while another owned this
      //   resource has no bridge of its own installed
      if ($this->stale) {
         throw new LogicException('HTTP response resource was attached to another response while owned — a carried instance cannot serve interleaved deferred contexts; register it as a Response\Configs(Resources:) factory instead.');
      }

      // ! The generation token proves the Fiber is a live deferred context —
      //   and it is the one lifecycle hook that fires whether the work
      //   finishes or the peer leaves mid-wait (its wait throws, or its Fiber
      //   is destroyed): either way the client is released, so no keep-alive
      //   connection outlives the deferral on the worker reactor
      // ? A handoff (SSE head, nested defer) settles the generation while its
      //   Fiber keeps running: settle() unpublishes the alias, so a settled
      //   context reads exactly like one that never was — the wait capability
      //   is gone either way
      $Token = Cancellation::fetch($Fiber);
      if ($Token === null || $Token->check()) {
         throw new LogicException('HTTP response resource must be used inside a live deferred context — call it from defer(), before handing off to SSE or a nested defer().');
      }

      $this->Fiber = $Fiber;
      $Token->observe(function (Cancellation $Observed, bool $cancelled): void {
         $this->release();
      });
   }

   /**
    * Release the deferred context and every connection its client still holds.
    */
   private function release (): void
   {
      $this->Fiber = null;
      $this->postponed = false;

      // ! Every generation dials afresh: dispose() tears down pooled keep-alive
      //   connections even when the deferred Fiber suspended inside `$Sink`/`$Source`,
      //   and `unpark()` always runs in `finally` to retire the notifier socketpair.
      try {
         $this->Client->dispose();
      }
      finally {
         $this->Client->unpark();
      }
   }
}
