<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes;


use const JSON_ERROR_DEPTH;
use const PHP_INT_MAX;
use function array_key_exists;
use function explode;
use function hrtime;
use function in_array;
use function intdiv;
use function is_array;
use function is_finite;
use function json_last_error;
use function json_validate;
use function max;
use function min;
use function preg_match;
use function spl_object_id;
use function strlen;
use function strtolower;
use function substr_count;
use function trim;
use function usleep;
use Closure;
use Fiber;
use InvalidArgumentException;
use JsonException;
use LogicException;
use OverflowException;
use SensitiveParameter;
use Throwable;
use ValueError;

use const Bootgly\WPI;
use Bootgly\ABI\Data\URI;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\API\RPC\MCP;
use Bootgly\API\RPC\MCP_Client\Exchange;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\API\RPC\MCP_Client\Reply;
use Bootgly\API\RPC\MCP_Client\Transport;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Modules\HTTP\Client\RetryAfter;
use Bootgly\WPI\Modules\HTTP\Client\SSE;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response as Answer;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\HTTP;


/**
 * The Streamable HTTP transport of the MCP client: every message is one
 * `POST` to the endpoint (`application/json`, or a streamed `text/event-stream`
 * decoded incrementally via `Bootgly\WPI\Modules\HTTP\Client\SSE` and returned
 * as soon as the JSON-RPC response with the request's id arrives).
 *
 * ```php
 * $Client = new MCP_Client(
 *    new MCP_Client_CLI('https://engine.example.com/mcp', Token: static fn (): null|string => $Tokens->fetch()),
 *    name: 'App', version: '1.0.0'
 * );
 * ```
 *
 * It builds and owns its HTTP client — embedded, HTTP/1.1, no redirect ever
 * followed, no retry — and takes from the application only the endpoint, the
 * timeouts, TLS options and a `Resolution` closure (the dial seam where an
 * application vets the addresses: the transport itself vets no destination).
 *
 * - **Streamed SSE answers** — events are decoded incrementally as chunks
 *   arrive; notifications and server requests before the matched response are
 *   skipped. Once the response matching the request's id arrives, a stream
 *   that ends in the bytes already read or within a short keep-alive grace
 *   completes normally and keeps its pooled connection; a stream that remains
 *   open is cancelled so the call returns without waiting for the timeout.
 * - **`Last-Event-ID` resume** — when a legacy-era `text/event-stream` answer
 *   ends or breaks before the matched response after committing at least one
 *   event `id`, the transport resumes it via `GET` carrying `Last-Event-ID`,
 *   up to `MCP_Client_CLI::RESUMES` attempts, honoring server `retry:` delays
 *   strictly within the call deadline (never exceeding it, and never re-POSTing
 *   a call).
 * - **`Retry-After` surfacing** — any `Retry-After` header (delta-seconds or
 *   HTTP-date) is parsed into raw non-negative seconds on `Reply::$retryAfter`
 *   (and surfaced on `Failure::$retryAfter`) without auto-retrying.
 * - **Token hook** — `Token: fn (): null|string`, called once per HTTP request
 *   (the probe, `initialize`, every notification, call, resume `GET`, and
 *   `DELETE`); the token is sent as `Authorization: Bearer <token>`, never
 *   cached, never put in a URL, never sent after a redirect (none is
 *   followed); `null` sends none. A `401`/`403` raises `Failure`
 *   (`Authentication`) with the challenge; the application refreshes and calls
 *   again.
 * - **Commands and jobs** — it runs on its own event loop and blocks the
 *   caller, for as long as the caller keeps it.
 * - **Request handlers** — inside `defer()`, pass the deferral's `Response`:
 *   the transport mounts an HTTP response resource of its own on it and parks
 *   the deferred Fiber on the worker reactor while the server answers (and
 *   during any `retry:` wait). One client per deferral: a call from another
 *   deferred context while it is owned raises `LogicException`. Built inside a
 *   live deferral without the `Response`, it raises `LogicException` (its own
 *   loop would block the worker).
 *
 * Not supported: server requests on a stream (skipped), the standalone `GET`
 * listening stream.
 */
final class MCP_Client_CLI extends Transport
{
   use Redactable;


   /** Most `GET` resume attempts with `Last-Event-ID` for one broken legacy-era SSE stream. */
   public const int RESUMES = 5;
   /** Keep-alive grace after the matched SSE event arrives, in nanoseconds (50 ms). */
   private const int GRACE = 50_000_000;
   /** Maximum trailing bytes accepted during the keep-alive grace before cancelling. */
   private const int GRACE_BYTES = 4_096;
   /** A valid `Mcp-Session-Id`: visible ASCII, at most 256 bytes. */
   private const string SESSION = '/^[\x21-\x7E]{1,256}$/D';
   /** A valid `Last-Event-ID` header value: no C0/DEL control bytes, at most 4 KiB. */
   private const string EVENT_ID = '/^[^\x00-\x08\x0A-\x1F\x7F]{1,4096}$/D';
   /** Transport disconnect statuses eligible for legacy-era `Last-Event-ID` `GET` resume. */
   private const array DISCONNECTS = ['Truncated Response', 'Connection Lost', 'Connection Closed'];

   // * Config
   /** The endpoint, its userinfo redacted (the userinfo is never sent). */
   public private(set) string $URL;
   /** Seconds the answer may take once connected (the HTTP client's `timeout`). */
   public private(set) int|float $timeout;
   /** Seconds the name's lookup, the connection and the TLS handshake may take. */
   public private(set) int|float $connectTimeout;
   /**
    * The largest answer, in bytes, head included (enforced on both buffered
    * JSON responses and streamed SSE responses): past it the call fails
    * (`Transport`).
    */
   public private(set) int $bytes;
   /**
    * Opt-in IP literal vetting through `$Resolution` (`HTTP_Client_CLI::$resolveLiterals`).
    *
    * When `true`, URLs whose host is an IP literal also pass through
    * `$Resolution` alongside host names with the endpoint's port.
    */
   public private(set) bool $resolveLiterals;

   // * Data
   /** `fn (): null|string` — the bearer token for one request. */
   #[Secret]
   private null|Closure $Token;
   /**
    * TLS stream context options (`https` endpoints; `[]` = the secure defaults).
    *
    * @var null|array<string,mixed>
    */
   #[Secret(['passphrase'])]
   private null|array $secure;
   /** The dial seam: `HTTP_Client_CLI->Resolution`. */
   private null|Closure $Resolution;

   // * Metadata
   /** The endpoint's host (its userinfo is never kept). */
   private string $host;
   /** The endpoint's port (the scheme's default when none). */
   private int $port;
   /** The request target: path and query. */
   private string $target;
   /** The HTTP client on its own loop (commands, jobs). */
   private null|HTTP_Client_CLI $Client = null;
   /** The HTTP response resource on the worker reactor (request handlers). */
   private null|HTTP $Resource = null;
   /**
    * The last legacy session id sent (for the `DELETE`): only one the client
    * accepted and sent back — one it refused is never sent again.
    */
   #[Secret]
   private null|string $session = null;
   /** The revision of that session. */
   private string $revision = '';


   /**
    * @param string $URL The endpoint (`http://` or `https://`).
    * @param null|Closure $Token `fn (): null|string` — the bearer token, asked once per HTTP request.
    * @param int|float $timeout Seconds the answer may take once connected.
    * @param int|float $connectTimeout Seconds the lookup, the connection and the TLS handshake may take.
    * @param int $bytes The largest answer, in bytes (4 MiB, like the stdio client's line).
    * @param null|array<string,mixed> $secure TLS stream context options (null: the defaults on `https`).
    * @param null|Closure $Resolution The dial's name resolution (`HTTP_Client_CLI->Resolution`
    *        signature) — where the application refuses private addresses or disallowed ports.
    * @param null|Response $Response The deferral's Response, inside `defer()`: the worker reactor is adopted.
    * @param bool $resolveLiterals Opt in to passing IP-literal endpoint hosts through `$Resolution` too.
    *
    * @throws InvalidArgumentException A URL that is not an absolute `http(s)` URL, a non-positive timeout or size.
    * @throws LogicException Built inside a live deferral without its `Response`.
    */
   public function __construct (
      #[SensitiveParameter] string $URL,
      #[SensitiveParameter] null|Closure $Token = null,
      int|float $timeout = 30,
      int|float $connectTimeout = 30,
      int $bytes = 4_194_304,
      #[SensitiveParameter] null|array $secure = null,
      null|Closure $Resolution = null,
      null|Response $Response = null,
      bool $resolveLiterals = false
   )
   {
      // ? The endpoint
      try {
         $URI = new URI($URL);
      }
      catch (ValueError) {
         throw new InvalidArgumentException('MCP HTTP client: the endpoint is not a valid URL.');
      }
      if ($URI->scheme !== 'http' && $URI->scheme !== 'https') {
         throw new InvalidArgumentException('MCP HTTP client: the endpoint must be an http or https URL.');
      }
      if (($timeout > 0) === false || ($connectTimeout > 0) === false) {
         throw new InvalidArgumentException('MCP HTTP client: the timeouts must be positive.');
      }
      if ($bytes <= 0) {
         throw new InvalidArgumentException('MCP HTTP client: the answer size must be positive.');
      }
      // ? Its own loop would block a worker inside a deferral
      if ($Response === null) {
         $Fiber = Fiber::getCurrent();
         $Cancellation = $Fiber === null ? null : Cancellation::fetch($Fiber);
         if ($Cancellation !== null && $Cancellation->check() === false) {
            throw new LogicException('MCP HTTP client: inside a deferral, pass its Response — an own event loop would block the worker.');
         }
      }

      // * Config
      $this->URL = URI::redact($URL);
      $this->timeout = $timeout;
      $this->connectTimeout = $connectTimeout;
      $this->bytes = $bytes;
      $this->resolveLiterals = $resolveLiterals;

      // * Data
      $this->Token = $Token;
      $secure ??= $URI->scheme === 'https' ? [] : null;
      $this->secure = $secure;
      $this->Resolution = $Resolution;

      // * Metadata
      $port = $URI->port ?? ($URI->scheme === 'https' ? 443 : 80);
      $this->host = $URI->host;
      $this->port = $port;
      $this->target = ($URI->path === '' ? '/' : $URI->path) . ($URI->query === null ? '' : "?{$URI->query}");
      $this->peer = "{$URI->scheme}://{$URI->host}:{$port}{$this->target}";
      $this->HTTP = true;

      // @ The worker reactor: an HTTP resource of its own, mounted on the deferral's Response
      if ($Response !== null) {
         $Resource = new HTTP(
            host: $URI->host,
            port: $port,
            secure: $secure,
            timeout: $timeout,
            connectTimeout: $connectTimeout,
            maxRedirects: 0,
            maxRetries: 0,
            enableHTTP2: false
         );
         $this->configure($Resource->Client);
         $this->Resource = $Resource;
         $Response->mount($Resource, 'MCP_Client_CLI#' . spl_object_id($this));
      }
   }

   /**
    * `POST` one message and stream its answer incrementally (`application/json`
    * or `text/event-stream`). For a broken legacy-era SSE stream that emitted
    * an event id, resumes via `GET` with `Last-Event-ID` without ever re-POSTing.
    *
    * @throws Failure `Transport` (no answer), `Timeout` (past the deadline) or
    *         `Protocol` (a `200` without the answer, an unexpected media type).
    * @throws LogicException In a request handler, from another deferred context than the owner's.
    */
   public function send (Exchange $Exchange): Reply
   {
      // ! The headers: the client's, then the wire's
      $headers = [
         'Content-Type' => 'application/json',
         'Accept' => 'application/json, text/event-stream'
      ];
      foreach ($Exchange->headers as $name => $value) {
         $headers[$name] = $value;
      }
      if ($Exchange->session !== null) {
         $headers['Mcp-Session-Id'] = $Exchange->session;
         $this->session = $Exchange->session;
         $this->revision = $Exchange->revision;
      }

      $legacy = in_array($Exchange->revision, MCP::STATELESS, true) === false;

      // @ Initial POST (never re-POSTed!)
      $Outcome = $this->stream(
         method: 'POST',
         headers: $headers,
         body: $Exchange->message,
         deadline: $Exchange->deadline,
         monotonicDeadline: null,
         id: $Exchange->id,
         sseOnly: false,
         legacy: $legacy,
         SSE: null
      );

      // ?: Matched SSE response arrived on the initial POST
      if ($Outcome['matched'] !== null) {
         return new Reply(
            $Outcome['status'],
            $Outcome['session'],
            $Outcome['matched'],
            $Outcome['challenge'],
            $Outcome['retryAfter']
         );
      }

      // ?: Non-SSE 200 or non-200 response (or notification)
      if ($Outcome['sse'] === false) {
         $status = $Outcome['status'];
         $body = $Outcome['body'];
         if ($status === 200 && $Exchange->id !== null) {
            return new Reply(
               $status,
               $Outcome['session'],
               $body,
               $Outcome['challenge'],
               $Outcome['retryAfter']
            );
         }

         return new Reply(
            $status,
            $Outcome['session'],
            self::check($body) ? $body : null,
            $Outcome['challenge'],
            $Outcome['retryAfter']
         );
      }

      // ? Broken or closed SSE stream with no matched response: resume via GET
      //   ONLY for legacy-era requests that received a valid Last-Event-ID
      $SSE = $Outcome['SSE'];
      $initialSession = $Outcome['session'];
      $lastStatus = $Outcome['code'] === 0 ? 0 : $Outcome['status'];
      $lastError = $Outcome['errorStatus'];

      // ! Anchor the call's answer/resume budget at the initial POST post-connect
      //   dispatch timestamp (after connectTimeout), bounded additionally by any caller Exchange deadline
      $anchor = $Outcome['dispatchedAt'] !== 0 ? $Outcome['dispatchedAt'] : (int) hrtime(true);
      $span = $this->timeout * 1_000_000_000;
      $ownDeadline = is_finite($span) && $span < PHP_INT_MAX - $anchor
         ? $anchor + (int) $span
         : PHP_INT_MAX;
      $callDeadline = $Exchange->deadline !== null
         ? min($ownDeadline, $Exchange->deadline)
         : $ownDeadline;

      if (
         $legacy
         && $Exchange->id !== null
         && $SSE !== null
         && preg_match(self::EVENT_ID, $SSE->lastEventId) === 1
      ) {
         $resumeSession = $Exchange->session;
         if (
            $resumeSession === null
            && $initialSession !== null
            && preg_match(self::SESSION, $initialSession) === 1
         ) {
            $resumeSession = $initialSession;
         }

         // @@ Bounded GET resume loop (never re-POSTs!)
         for ($attempt = 1; $attempt <= self::RESUMES; $attempt++) {
            $lastEventId = $SSE->lastEventId;
            if (preg_match(self::EVENT_ID, $lastEventId) !== 1) {
               break;
            }

            $remainingNs = $callDeadline - (int) hrtime(true);
            if ($remainingNs <= 0) {
               throw new Failure(Kinds::Timeout, 'MCP HTTP client: GET resume timed out.');
            }

            $retryMs = $SSE->retry;
            if ($retryMs !== null && $retryMs > 0) {
               $retryNs = $retryMs > intdiv(PHP_INT_MAX, 1_000_000)
                  ? PHP_INT_MAX
                  : $retryMs * 1_000_000;
               // ? Server retry: delay must never exceed the remaining call deadline
               if ($retryNs >= $remainingNs) {
                  throw new Failure(Kinds::Timeout, 'MCP HTTP client: GET resume retry delay exceeds the call deadline.');
               }
               $this->pause($retryNs);
               if ($callDeadline - (int) hrtime(true) <= 0) {
                  throw new Failure(Kinds::Timeout, 'MCP HTTP client: GET resume timed out.');
               }
            }

            $resumeHeaders = [
               'Accept' => SSE::TYPE,
               'Last-Event-ID' => $lastEventId
            ];
            if ($Exchange->revision !== '') {
               $resumeHeaders['MCP-Protocol-Version'] = $Exchange->revision;
            }
            if ($resumeSession !== null) {
               $resumeHeaders['Mcp-Session-Id'] = $resumeSession;
            }

            // @ Preserve `$lastEventId` and `$retry` across reconnection per WHATWG §9.2.6
            $SSE->reconnect();

            $Resumed = $this->stream(
               method: 'GET',
               headers: $resumeHeaders,
               body: null,
               deadline: null,
               monotonicDeadline: $callDeadline === PHP_INT_MAX ? null : $callDeadline,
               id: $Exchange->id,
               sseOnly: true,
               legacy: true,
               SSE: $SSE
            );

            // ?: Matched JSON-RPC response arrived on this GET resume leg
            if ($Resumed['matched'] !== null) {
               return new Reply(
                  $Resumed['status'],
                  $Resumed['session'] ?? $initialSession,
                  $Resumed['matched'],
                  $Resumed['challenge'],
                  $Resumed['retryAfter']
               );
            }

            // ? Auth refusal on GET resume: surface challenge without re-POSTing
            $resumeStatus = $Resumed['status'];
            if ($resumeStatus === 401 || $resumeStatus === 403) {
               return new Reply(
                  $resumeStatus,
                  null,
                  null,
                  $Resumed['challenge'],
                  $Resumed['retryAfter']
               );
            }

            // ? Any other non-200 HTTP status on GET resume: fail directly so
            //   MCP_Client never re-initializes and re-POSTs the original call
            if ($resumeStatus !== 200 && $Resumed['code'] !== 0) {
               throw new Failure(
                  $resumeStatus >= 500 || $resumeStatus === 408 || $resumeStatus === 429
                     ? Kinds::Transport
                     : Kinds::Protocol,
                  "MCP HTTP client: GET failed (HTTP {$resumeStatus}).",
                  $resumeStatus,
                  retryAfter: $Resumed['retryAfter']
               );
            }

            $lastStatus = $Resumed['code'] === 0 ? 0 : $resumeStatus;
            $lastError = $Resumed['errorStatus'];

            // ? Only continue resuming if the GET opened an SSE stream or suffered a transport disconnect
            if ($Resumed['sse'] === false) {
               break;
            }
         }
      }

      // ? No matched response arrived (after initial stream or resume cap)
      if ($lastStatus === 0) {
         $error = $lastError !== '' ? $lastError : 'Connection Lost';

         throw new Failure(Kinds::Transport, "MCP HTTP client: stream interrupted ({$error}).");
      }

      throw new Failure(Kinds::Protocol, 'MCP HTTP client: the event stream holds no answer to the request.', $lastStatus);
   }

   /**
    * End a legacy session with its `DELETE` (best effort: a `405` or a
    * failure is ignored) — one the client refused before using it, or the
    * one `close()` ends.
    *
    * @param string $session The `Mcp-Session-Id` to end.
    * @param string $revision The protocol revision the `DELETE` names; empty for none.
    */
   public function end (#[SensitiveParameter] string $session, string $revision): void
   {
      // !
      $headers = ['Mcp-Session-Id' => $session];
      if ($revision !== '') {
         $headers['MCP-Protocol-Version'] = $revision;
      }

      // @
      try {
         $this->request('DELETE', $headers, null, null);
      }
      catch (Throwable) {
         // ! Best effort
      }
   }

   /**
    * End the legacy session with a `DELETE` (best effort: a `405` or a
    * failure is ignored) and close the connections.
    */
   public function close (): void
   {
      // @
      try {
         if ($this->session !== null) {
            $this->end($this->session, $this->revision);
         }
      }
      finally {
         $this->session = null;
         $this->revision = '';
         $this->Client?->abort();
      }
   }

   /**
    * Execute one streamed HTTP leg (`POST` or resume `GET`), decoding
    * `text/event-stream` incrementally through `Client\SSE` and returning
    * structured outcome state.
    *
    * @param array<string,string> $headers
    *
    * @return array{
    *    code:int,
    *    status:int,
    *    errorStatus:string,
    *    session:null|string,
    *    challenge:null|string,
    *    retryAfter:null|int,
    *    body:string,
    *    sse:bool,
    *    matched:null|string,
    *    dispatchedAt:int,
    *    SSE:null|SSE
    * }
    *
    * @throws Failure
    */
   private function stream (
      string $method,
      #[SensitiveParameter] array $headers,
      null|string $body,
      null|int $deadline,
      null|int $monotonicDeadline,
      null|int $id,
      bool $sseOnly,
      bool $legacy,
      null|SSE $SSE
   ): array
   {
      $Client = $this->Resource->Client ?? $this->build();

      // ! Per-leg streaming state captured by `$Sink`
      $headed = false;
      $status = 0;
      $session = null;
      $challenge = null;
      $retryAfter = null;
      $type = '';
      $isSSE = false;
      $matched = null;
      $buffered = '';
      $trailing = 0;
      $tooLarge = false;
      $badType = false;
      $graceTimer = 0;
      $graceDeadline = 0;

      $Sink = function (string $chunk, Answer $Response) use (
         $Client,
         $id,
         $sseOnly,
         $deadline,
         $monotonicDeadline,
         &$headed,
         &$status,
         &$session,
         &$challenge,
         &$retryAfter,
         &$type,
         &$isSSE,
         &$SSE,
         &$matched,
         &$buffered,
         &$trailing,
         &$tooLarge,
         &$badType,
         &$graceTimer,
         &$graceDeadline
      ): bool {
         // @ First chunk: inspect response status and headers once
         if ($headed === false) {
            $headed = true;
            $status = $Response->code;
            $session = $Response->Header->get('mcp-session-id');
            $challenge = $Response->Header->get('www-authenticate');
            $retryAfter = RetryAfter::parse($Response->Header->get('retry-after'));
            $type = strtolower(trim(explode(';', (string) $Response->Header->get('content-type'))[0]));

            if ($status === 200 && $id !== null) {
               if ($type === SSE::TYPE) {
                  $isSSE = true;
                  $SSE ??= new SSE(maxEventBytes: $this->bytes);
               }
               else if ($sseOnly || $type !== 'application/json') {
                  $badType = true;

                  return false;
               }
            }
         }

         // ? Already matched on SSE: tolerate only brief trailing bytes during keep-alive grace
         if ($matched !== null) {
            $trailing += strlen($chunk);
            if ($trailing > self::GRACE_BYTES || (int) hrtime(true) >= $graceDeadline) {
               return false;
            }

            return true;
         }

         // ?: Non-SSE response: accumulate body (total wire bytes enforced by `HTTP_Client_CLI::$maxWireBytes`)
         if ($isSSE === false) {
            $buffered .= $chunk;

            return true;
         }

         // @ Streamed SSE response: decode incrementally
         /** @var SSE $SSE */
         try {
            $Events = $SSE->feed($chunk);
         }
         catch (OverflowException) {
            $tooLarge = true;

            return false;
         }

         foreach ($Events as $Event) {
            if ($id !== null && self::match($Event->data, $id)) {
               $matched = $Event->data;

               // ? No keep-alive connection to preserve: stop the stream at once
               if ($Response->closeConnection) {
                  return false;
               }

               // @ Keep-alive: allow a short grace for the server's terminal chunk so
               //   the pooled connection stays alive; cancel only if still open after grace
               $now = (int) hrtime(true);
               $anchor = $Client->dispatchedAt !== 0 ? $Client->dispatchedAt : $now;
               $span = $this->timeout * 1_000_000_000;
               $ownDeadline = is_finite($span) && $span < PHP_INT_MAX - $anchor
                  ? $anchor + (int) $span
                  : PHP_INT_MAX;
               $bound = $monotonicDeadline !== null
                  ? min($ownDeadline, $monotonicDeadline)
                  : ($deadline !== null ? min($ownDeadline, $deadline) : $ownDeadline);
               $graceDeadline = min($bound, $now <= PHP_INT_MAX - self::GRACE ? $now + self::GRACE : PHP_INT_MAX);
               if ($graceDeadline <= $now) {
                  return false;
               }
               $graceTimer = $Client->Event->defer($graceDeadline, static function () use ($Client, $Response): void {
                  $Client->cancel($Response);
               });

               return true;
            }
         }

         return true;
      };

      // ! Decide which code-0 outcomes are handled here instead of throwing directly in request()
      $Accept = static function (Answer $Answer) use (
         $legacy,
         $id,
         $sseOnly,
         &$matched,
         &$tooLarge,
         &$badType,
         &$isSSE,
         &$SSE
      ): bool {
         if ($matched !== null || $tooLarge || $badType) {
            return true;
         }

         return $legacy
            && $id !== null
            && ($sseOnly || ($isSSE && $SSE !== null && preg_match(self::EVENT_ID, $SSE->lastEventId) === 1))
            && in_array($Answer->status, self::DISCONNECTS, true);
      };

      try {
         $Answer = $this->request($method, $headers, $body, $deadline, $Sink, $Accept, $monotonicDeadline);
      }
      finally {
         if ($graceTimer !== 0) {
            $Client->Event->cancel($graceTimer);
         }
      }

      // ? Empty-body responses (or 0-chunk GET disconnects) never invoked `$Sink`
      if ($headed === false) {
         if ($Answer->code === 0) {
            $status = 0;
            $isSSE = $sseOnly;
         }
         else {
            $status = $Answer->code;
            $session = $Answer->Header->get('mcp-session-id');
            $challenge = $Answer->Header->get('www-authenticate');
            $retryAfter = RetryAfter::parse($Answer->Header->get('retry-after'));
            $type = strtolower(trim(explode(';', (string) $Answer->Header->get('content-type'))[0]));

            if ($status === 200 && $id !== null) {
               if ($type === SSE::TYPE) {
                  $isSSE = true;
               }
               else if ($sseOnly || $type !== 'application/json') {
                  $badType = true;
               }
            }
         }
      }

      if ($tooLarge) {
         throw new Failure(Kinds::Transport, "MCP HTTP client: {$method} failed (Response Too Large).");
      }
      if ($badType) {
         $expected = $sseOnly ? 'an event stream' : 'JSON or an event stream';

         throw new Failure(Kinds::Protocol, "MCP HTTP client: the answer is {$type}, not {$expected}.", $status);
      }

      $SSE?->finish();

      // :
      return [
         'code' => $Answer->code,
         'status' => $status,
         'errorStatus' => $Answer->status,
         'session' => $session,
         'challenge' => $challenge,
         'retryAfter' => $retryAfter,
         'body' => $buffered,
         'sse' => $isSSE,
         'matched' => $matched,
         'dispatchedAt' => $Client->dispatchedAt,
         'SSE' => $SSE
      ];
   }

   /**
    * Send one HTTP request — the token asked for it now — and return the
    * response (optionally streaming chunks to `$Sink`).
    *
    * @param array<string,string> $headers
    * @param null|Closure(string,Answer):mixed $Sink
    * @param null|Closure(Answer):bool $Accept Optional predicate allowing handled code-0 outcomes to return.
    * @param null|int $monotonicDeadline Optional combined monotonic deadline (ns) applied without halving.
    *
    * @throws Failure `Timeout` or `Transport` when no usable answer arrived.
    */
   private function request (
      string $method,
      #[SensitiveParameter] array $headers,
      null|string $body,
      null|int $deadline,
      null|Closure $Sink = null,
      null|Closure $Accept = null,
      null|int $monotonicDeadline = null
   ): Answer
   {
      // ! The token, once per request
      if ($this->Token !== null) {
         $token = ($this->Token)();
         if ($token !== null) {
            $headers['Authorization'] = "Bearer {$token}";
         }
      }
      // ! The client and its budget
      $Client = $this->Resource->Client ?? $this->build();
      $timeout = $this->timeout;
      $connectTimeout = $this->connectTimeout;
      // ? An Exchange deadline (cancellation): the dial and the answer are two
      //   windows of the HTTP client, so each gets half of what remains —
      //   together they never pass it
      if ($deadline !== null) {
         $remaining = max(0.001, ($deadline - hrtime(true)) / 1_000_000_000) / 2;
         $timeout = min($timeout, $remaining);
         $connectTimeout = min($connectTimeout, $remaining);
      }
      $Client->timeout = $timeout;
      $Client->connectTimeout = $connectTimeout;
      $previousDeadline = $Client->monotonicDeadline;
      $Client->monotonicDeadline = $monotonicDeadline;

      // @
      try {
         if ($Sink !== null) {
            $Answer = $this->Resource !== null
               ? $this->Resource->on(RequestEvents::Receive, $Sink)->request($method, $this->target, $headers, $body)
               : $Client->on(RequestEvents::Receive, $Sink)->request($method, $this->target, $headers, $body);
         }
         else {
            $Answer = $this->Resource !== null
               ? $this->Resource->request($method, $this->target, $headers, $body)
               : $Client->request($method, $this->target, $headers, $body);
         }
      }
      finally {
         $Client->monotonicDeadline = $previousDeadline;
      }
      if ($Answer instanceof Answer === false) {
         throw new Failure(Kinds::Transport, 'MCP HTTP client: no answer.');
      }

      // ? No complete answer (unless explicitly accepted by the streaming caller)
      if ($Answer->code === 0 && ($Accept === null || $Accept($Answer) === false)) {
         $status = $Answer->status;

         throw new Failure(
            $status === 'Timeout' ? Kinds::Timeout : Kinds::Transport,
            "MCP HTTP client: {$method} failed ({$status})."
         );
      }

      // :
      return $Answer;
   }

   /**
    * Pause for `$nanoseconds` before a `Last-Event-ID` resume attempt — parking
    * the deferred Fiber non-blockingly on the worker reactor inside `defer()`
    * via `WPI->Response->sleep()`, or sleeping monotonically in standalone CLI mode.
    */
   private function pause (int $nanoseconds): void
   {
      // ?
      if ($nanoseconds <= 0) {
         return;
      }

      // ?: Inside a deferral: park the live deferred Fiber on one monotonic timer
      if ($this->Resource !== null) {
         WPI->Response->sleep($nanoseconds / 1_000_000_000);

         return;
      }

      // @ Standalone: bounded monotonic sleep
      $now = (int) hrtime(true);
      $until = $nanoseconds < PHP_INT_MAX - $now ? $now + $nanoseconds : PHP_INT_MAX;
      while (($left = $until - (int) hrtime(true)) > 0) {
         usleep((int) min(100_000, max(1, intdiv($left, 1_000))));
      }
   }

   /**
    * The HTTP client on its own loop, built once.
    */
   private function build (): HTTP_Client_CLI
   {
      // ?:
      if ($this->Client !== null) {
         return $this->Client;
      }

      // !
      $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
      $Client->configure(new HTTP_Client_CLI\Configs(
         host: $this->host,
         port: $this->port,
         workers: 0,
         secure: $this->secure,
         enableHTTP2: false
      ));
      $this->configure($Client);

      // :
      return $this->Client = $Client;
   }

   /**
    * The policies of every HTTP client this transport owns: no redirect, no
    * retry, the answer bound, the application's dial seam.
    */
   private function configure (HTTP_Client_CLI $Client): void
   {
      // @
      $Client->maxResponseBytes = $this->bytes;
      $Client->maxWireBytes = $this->bytes;
      $Client->maxRedirects = 0;
      $Client->maxRetries = 0;
      $Client->retryOn = [];
      $Client->resolveLiterals = $this->resolveLiterals;
      if ($this->Resolution !== null) {
         $Client->Resolution = $this->Resolution;
      }
   }

   /**
    * Whether a message is the JSON-RPC response to request `$id`.
    */
   private static function match (string $message, int $id): bool
   {
      // ? Fast-reject non-object or syntax-invalid payloads without JsonException trace overhead
      $trimmed = trim($message, " \t\r\n");
      if ($trimmed === '' || $trimmed[0] !== '{' || $trimmed[-1] !== '}') {
         return false;
      }
      if (
         json_validate($trimmed) === false
         && (
            json_last_error() !== JSON_ERROR_DEPTH
            || strlen($trimmed) <= self::CONTAINERS
            || substr_count($trimmed, '{') + substr_count($trimmed, '[') <= self::CONTAINERS
         )
      ) {
         return false;
      }

      // !
      try {
         $decoded = self::decode($trimmed);
      }
      catch (JsonException) {
         return false;
      }

      // :
      return is_array($decoded)
         && array_key_exists('method', $decoded) === false
         && ($decoded['id'] ?? null) === $id
         && (array_key_exists('result', $decoded) || array_key_exists('error', $decoded));
   }

   /**
    * Whether a body is a JSON-RPC response object (any id).
    */
   private static function check (string $body): bool
   {
      // ?
      $trimmed = trim($body, " \t\r\n");
      if ($trimmed === '' || $trimmed[0] !== '{' || $trimmed[-1] !== '}') {
         return false;
      }
      if (
         json_validate($trimmed) === false
         && (
            json_last_error() !== JSON_ERROR_DEPTH
            || strlen($trimmed) <= self::CONTAINERS
            || substr_count($trimmed, '{') + substr_count($trimmed, '[') <= self::CONTAINERS
         )
      ) {
         return false;
      }

      // !
      try {
         $decoded = self::decode($trimmed);
      }
      catch (JsonException) {
         return false;
      }

      // :
      return is_array($decoded)
         && array_key_exists('method', $decoded) === false
         && (array_key_exists('result', $decoded) || array_key_exists('error', $decoded));
   }
}
