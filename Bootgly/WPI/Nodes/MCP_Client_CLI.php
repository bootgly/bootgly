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


use function array_key_exists;
use function explode;
use function hrtime;
use function is_array;
use function max;
use function min;
use function spl_object_id;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function trim;
use Closure;
use Fiber;
use InvalidArgumentException;
use JsonException;
use LogicException;
use SensitiveParameter;
use Throwable;
use ValueError;

use Bootgly\ABI\Data\URI;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\API\RPC\MCP_Client\Exchange;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\API\RPC\MCP_Client\Reply;
use Bootgly\API\RPC\MCP_Client\Transport;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response as Answer;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\HTTP;


/**
 * The Streamable HTTP transport of the MCP client: every message is one
 * `POST` to the endpoint, every answer is read whole (`application/json`, or a
 * buffered `text/event-stream` whose JSON-RPC response with the request's id
 * is the answer).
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
 * - **Token hook** — `Token: fn (): null|string`, called once per HTTP request
 *   (the probe, `initialize`, every notification and call, the `DELETE`); the
 *   token is sent as `Authorization: Bearer <token>`, never cached, never put
 *   in a URL, never sent after a redirect (none is followed); `null` sends
 *   none. A `401`/`403` raises `Failure` (`Authentication`) with the
 *   challenge; the application refreshes and calls again.
 * - **Commands and jobs** — it runs on its own event loop and blocks the
 *   caller, for as long as the caller keeps it.
 * - **Request handlers** — inside `defer()`, pass the deferral's `Response`:
 *   the transport mounts an HTTP response resource of its own on it and parks
 *   the deferred Fiber on the worker reactor while the server answers. One
 *   client per deferral: a call from another deferred context while it is
 *   owned raises `LogicException`. Built inside a live deferral without the
 *   `Response`, it raises `LogicException` (its own loop would block the
 *   worker).
 *
 * Not supported: answers that keep their event stream open after the answer
 * (the call fails at the timeout), server requests on a stream (skipped), the
 * `GET` listening stream.
 */
final class MCP_Client_CLI extends Transport
{
   use Redactable;


   // * Config
   /** The endpoint, its userinfo redacted (the userinfo is never sent). */
   public private(set) string $URL;
   /** Seconds the answer may take once connected (the HTTP client's `timeout`). */
   public private(set) int|float $timeout;
   /** Seconds the name's lookup, the connection and the TLS handshake may take. */
   public private(set) int|float $connectTimeout;
   /**
    * The largest answer, in bytes, head included (the HTTP client's
    * `maxResponseBytes`): past it the call fails (`Transport`). An answer is
    * buffered and decoded whole, so this bounds the memory a server can make
    * the caller spend.
    */
   public private(set) int $bytes;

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
    *        signature) — where the application refuses private addresses.
    * @param null|Response $Response The deferral's Response, inside `defer()`: the worker reactor is adopted.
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
      null|Response $Response = null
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
      if ($timeout <= 0 || $connectTimeout <= 0) {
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
    * `POST` one message and read its answer whole.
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

      // @
      $Answer = $this->request('POST', $headers, $Exchange->message, $Exchange->deadline);

      // !
      $status = $Answer->code;
      $session = $Answer->Header->get('mcp-session-id');
      $challenge = $Answer->Header->get('www-authenticate');
      $body = $Answer->Body->raw;

      // ? A request answered: the message with its id
      if ($status === 200 && $Exchange->id !== null) {
         $type = strtolower(trim(explode(';', (string) $Answer->Header->get('content-type'))[0]));
         $message = match ($type) {
            'application/json' => $body,
            'text/event-stream' => self::scan($body, $Exchange->id),
            default => throw new Failure(Kinds::Protocol, "MCP HTTP client: the answer is {$type}, not JSON or an event stream.", $status)
         };
         if ($message === null) {
            throw new Failure(Kinds::Protocol, 'MCP HTTP client: the event stream holds no answer to the request.', $status);
         }

         return new Reply($status, $session, $message, $challenge);
      }

      // : Anything else: its body when it is a JSON-RPC response
      return new Reply($status, $session, self::check($body) ? $body : null, $challenge);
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
    * Send one HTTP request — the token asked for it now — and return the
    * complete answer.
    *
    * @param array<string,string> $headers
    *
    * @throws Failure `Timeout` or `Transport` when no complete answer arrived.
    */
   private function request (string $method, #[SensitiveParameter] array $headers, null|string $body, null|int $deadline): Answer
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
      // ? A deadline (the cancellation): the dial and the answer are two
      //   windows of the HTTP client, so each gets half of what remains —
      //   together they never pass it
      if ($deadline !== null) {
         $remaining = max(0.001, ($deadline - hrtime(true)) / 1_000_000_000) / 2;
         $timeout = min($timeout, $remaining);
         $connectTimeout = min($connectTimeout, $remaining);
      }
      $Client->timeout = $timeout;
      $Client->connectTimeout = $connectTimeout;

      // @
      $Answer = $this->Resource !== null
         ? $this->Resource->request($method, $this->target, $headers, $body)
         : $Client->request($method, $this->target, $headers, $body);
      if ($Answer instanceof Answer === false) {
         throw new Failure(Kinds::Transport, 'MCP HTTP client: no answer.');
      }

      // ? No complete answer
      if ($Answer->code === 0) {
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
      $Client->maxRedirects = 0;
      $Client->maxRetries = 0;
      $Client->retryOn = [];
      if ($this->Resolution !== null) {
         $Client->Resolution = $this->Resolution;
      }
   }

   /**
    * The JSON-RPC response with `$id` in a buffered event stream, raw; null
    * when none. Lines end in CRLF, LF or CR; a leading BOM is skipped; an
    * event ends at a blank line (one cut off at the end is not dispatched);
    * its `data:` lines are joined with `\n`; comments and other fields are
    * ignored.
    */
   private static function scan (string $body, int $id): null|string
   {
      // !
      if (str_starts_with($body, "\xEF\xBB\xBF")) {
         $body = substr($body, 3);
      }
      // ! Walked line by line in place: never split into an array (a body of
      //   line breaks would cost an element per byte), the current event's
      //   data kept as one string
      $length = strlen($body);
      $offset = 0;
      $data = '';
      $filled = false;

      // @@
      while ($offset < $length) {
         $size = strcspn($body, "\r\n", $offset);
         // ? What follows the last line break is never a whole line
         if ($offset + $size >= $length) {
            break;
         }
         $line = substr($body, $offset, $size);
         $offset += $size + ($body[$offset + $size] === "\r" && ($body[$offset + $size + 1] ?? '') === "\n" ? 2 : 1);

         // ? A blank line dispatches the event
         if ($line === '') {
            if ($filled && self::match($data, $id)) {
               return $data;
            }
            $data = '';
            $filled = false;

            continue;
         }
         // ? A comment
         if ($line[0] === ':') {
            continue;
         }

         $colon = strpos($line, ':');
         $field = $colon === false ? $line : substr($line, 0, $colon);
         if ($field !== 'data') {
            continue;
         }
         $value = $colon === false ? '' : substr($line, $colon + 1);
         if (str_starts_with($value, ' ')) {
            $value = substr($value, 1);
         }
         // (appended in place: a long event never copies its data per line)
         if ($filled) {
            $data .= "\n";
         }
         $data .= $value;
         $filled = true;
      }

      // :
      return null;
   }

   /**
    * Whether a message is the JSON-RPC response to request `$id`.
    */
   private static function match (string $message, int $id): bool
   {
      // !
      try {
         $decoded = self::decode($message);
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
      if ($body === '') {
         return false;
      }

      // !
      try {
         $decoded = self::decode($body);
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
