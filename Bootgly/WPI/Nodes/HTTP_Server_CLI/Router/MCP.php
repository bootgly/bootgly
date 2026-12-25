<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


use const JSON_ERROR_NONE;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_UNESCAPED_SLASHES;
use function array_is_list;
use function array_key_exists;
use function base64_decode;
use function bin2hex;
use function constant;
use function count;
use function crc32;
use function defined;
use function explode;
use function function_exists;
use function get_debug_type;
use function get_object_vars;
use function hash;
use function hash_equals;
use function in_array;
use function is_array;
use function is_finite;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function json_decode;
use function json_encode;
use function json_last_error;
use function max;
use function min;
use function posix_geteuid;
use function preg_match;
use function random_bytes;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function time;
use function trim;
use Closure;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

use Bootgly\ABI\Context;
use Bootgly\ABI\Resources\Cache;
use Bootgly\ACI\Logs\Logger;
use Bootgly\API\RPC;
use Bootgly\API\Security\Identity;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\SSE;


/**
 * Model Context Protocol over Streamable HTTP — the route handler that puts a
 * transport-independent `RPC\MCP` server on one endpoint:
 *
 * ```php
 * $Router->route('/mcp', new MCP($Server, origins: ['https://app.example.com']), [GET, POST, DELETE]);
 * ```
 *
 * - `POST` carries one JSON-RPC message (or batch). The answer is
 *   `application/json` or a one-event `text/event-stream`, whichever the
 *   client's `Accept` prefers; notifications alone get `202 Accepted`. A
 *   batch on a session that agreed `2025-06-18` or later (the revisions
 *   that removed batching; `RPC\MCP::BATCHES` lists those that keep it) is
 *   answered `400` with `-32600 Invalid Request`, none of it run.
 * - `initialize` issues an `Mcp-Session-Id` (128 random bits, never
 *   client-chosen) bound to the authenticated principal; every later request
 *   must carry it: `400` when missing, `404` when unknown, ended, expired or
 *   opened by another principal (the client then initializes again).
 * - `MCP-Protocol-Version`, when sent, must equal the revision agreed at
 *   `initialize` (`400` otherwise).
 * - `GET` opens the listening stream (heartbeats only: the server core sends
 *   no server-initiated messages), bounded per session; while it is open the
 *   session does not expire. `DELETE` ends the session.
 * - `Origin`, when present, must be in the `origins` allowlist (`403`
 *   otherwise) — the DNS-rebinding defence. A missing `Origin` is accepted:
 *   browsers always send it on `POST`/`DELETE`, and `GET` needs a session.
 *
 * With the server core's stateless revision on (`new RPC\MCP(..., stateless: true)`),
 * a `POST` that is not a lone `initialize` takes the **sessionless path** when
 * its body names the revision (`params._meta` carries
 * `io.modelcontextprotocol/protocolVersion`) or, sent without an
 * `Mcp-Session-Id`, its `MCP-Protocol-Version` is not a session revision
 * (`RPC\MCP::VERSIONS`). There no session is resumed, minted or renewed and an
 * `Mcp-Session-Id` is ignored (and removed from the request the application's
 * closures receive); before the call is dispatched, the headers must
 * agree with the body — `MCP-Protocol-Version` (required, one of
 * `RPC\MCP::STATELESS`, equal to the body's revision), `Mcp-Method` (= `method`)
 * and, for `tools/call`, `prompts/get` and `resources/read`, `Mcp-Name`
 * (= `params.name` / `params.uri`, plain or `=?base64?…?=`), each sent once —
 * and the body's `_meta` must carry the client capabilities. A notification
 * (`notifications/*`, no id) needs no header, but one it sends must agree the
 * same way, and its `_meta` must name a stateless revision. A refusal is
 * `400` with the request's id: `-32020` (header missing, repeated, malformed or
 * mismatched), `-32022` (unsupported revision, with `data.supported` and
 * `data.requested`), `-32602` (no revision or capabilities in `_meta`),
 * `-32600` (not one request object, or an id-less message that is not a
 * notification) or `-32700` (not JSON). The answer's status follows its error:
 * `-32020`/`-32021`/`-32022` → `400`, `-32601` → `404`, any other answer `200`
 * (an answer that is not `200` is always sent as `application/json`); a
 * notification is `202`. `Mcp-Param-*` headers are never read: tools whose
 * `inputSchema` uses `x-mcp-header` never reach a stateless client. A client
 * that leaves before its call starts never runs it; a running call that awaits
 * I/O is abandoned at that await (only its `finally` blocks run by default, or
 * a `Response\Eviction` unwinds out of the dispatcher and stops any remaining
 * batch calls when `Response::$deferredEviction` is enabled), and one that
 * never awaits runs to its end; nothing is written after the client left.
 * `GET` and `DELETE` serve session clients only.
 *
 * Sessions live in an ABI `Cache` — a 1 MiB shared-memory segment of their
 * own by default (about 5,000 sessions) — so a session opened on one worker is resumed on any other. A
 * session no request has resumed yet expires within a minute, so unused
 * `initialize` calls cannot hold the store for the whole TTL. Each call reaches
 * the application's closures with the request (`Request`) as their
 * `$context`, and runs as deferred work: a tool may await asynchronous I/O.
 *
 * The principal is read on arrival from `Request->identity`: an `Identity`
 * with an id, a non-empty string or an int binds the session — and so does
 * a user row (an array with an `id` key, an object with a public `id`
 * property) by that id, when it is a non-empty string (as an `Identity` with
 * that id) or an int (as that int); `null` is anonymous; any other value is
 * answered `500` before a session opens. An
 * authentication that must wait for I/O (a token stored in a database) runs
 * in the deferring mode of the `Authentication` middleware
 * (`new Authentication($Authenticating, deferred: true)`): the guards resolve
 * on the deferral's Request snapshot and the transport runs inside that
 * deferral, without deferring again. A handler that defers and invokes the
 * transport from inside works the same way.
 *
 * Bounds (both off by default). `timeout` gives a `POST`'s work a budget of
 * its own — the seconds it may stay parked, from its first suspension; past
 * it the call is answered JSON-RPC `-32001 Request timed out` (`200`, the
 * budget in `data.timeout`), logged as a warning and reported through the
 * server core's Reporter. The budget re-arms on every expiry, counted from
 * that expiry, and the messages of a batch share it until it expires: a
 * message still parked then is answered `-32001`, and work that catches the
 * `Timeout` and parks again is interrupted again. Inside a running deferral the work then hands off
 * to a nested one bounded by `timeout` (a second request snapshot): code after
 * `$next` in a middleware that is not `Sealing`, or after the transport call
 * in a handler, no longer reaches the answer. `sessions` bounds the live
 * sessions of one authenticated principal: an `initialize` past the bound
 * ends that principal's oldest session (its next request gets `404`); the
 * anonymous principal is never bounded. A principal's index is kept per
 * store and session lifetime (the `TTL`, or `max(TTL, 15)` while `GET` streams
 * are enabled): routes that share both share the bound, the minting route's
 * `sessions` applying; a route of another lifetime answers a capped session
 * with `404`, so it never outlives the index counting it. A batch (on a
 * revision that keeps batches) goes past `timeout`; the core's `batch: 0`
 * refuses batches.
 */
final class MCP
{
   /** The JSON-RPC error code carried by transport refusals. */
   public const int TRANSPORT_ERROR = -32000;
   /** Seconds a session survives before its first resumed request. */
   private const int PROVISIONAL = 60;
   /** Seconds between two ticks of a listening stream. */
   private const int INTERVAL = 5;
   /** Seconds a listening stream's slot is held without a tick (three ticks). */
   private const int LEASE = 15;
   /** Seconds between two sweeps of a full session store, across workers. */
   private const int SWEEP = 5;
   /** The request `_meta` key naming a stateless request's revision. */
   private const string REVISION = 'io.modelcontextprotocol/protocolVersion';
   /** The request `_meta` key carrying the client's capabilities. */
   private const string CAPABILITIES = 'io.modelcontextprotocol/clientCapabilities';
   /**
    * The methods whose `Mcp-Name` header mirrors a body field, by field.
    *
    * @var array<string,string>
    */
   private const array NAMES = ['tools/call' => 'name', 'prompts/get' => 'name', 'resources/read' => 'uri'];
   /** A header value made of visible ASCII, spaces and tabs only. */
   private const string VISIBLE = '/^[\x20-\x7E\t]*$/D';
   /** The fingerprint of the anonymous principal (`identify()` of `null`): never bounded. */
   private const string ANONYMOUS = '2f183a4e64493af3f377f745eda502363cd3e7ef6e4d266d444758de0a85fcc8';
   /** Seconds a principal's index outlives the sessions it lists. */
   private const int MARGIN = 5;

   // * Config
   /** The MCP server core this endpoint drives. */
   public private(set) RPC\MCP $Server;
   /**
    * The browser origins allowed to call (`scheme://host[:port]`, lowercase).
    *
    * @var array<int,string>
    */
   public private(set) array $origins;
   /**
    * Seconds a session survives without a request — an open listening stream
    * counts as one (sliding; each renewal grants at least 15 while `GET`
    * streams are enabled; a session never resumed lasts `min(TTL, 60)`).
    */
   public private(set) int $TTL;
   /** The largest request body accepted, in bytes. */
   public private(set) int $body;
   /** Listening streams one session may hold open at once; `0` answers `GET` with 405. */
   public private(set) int $streams;
   /**
    * Seconds a `POST`'s work may stay parked — the tool calls of one request,
    * from their first suspension — before it is answered `-32001`; `0` keeps
    * the server default (`Response::$deferredTimeout`) and, inside a running
    * deferral, the inline run under that deferral's budget.
    */
   public private(set) int|float $timeout;
   /**
    * Live sessions one authenticated principal may hold; an `initialize` past
    * it ends the principal's oldest session. `0` = unbounded; the anonymous
    * principal is never bounded.
    */
   public private(set) int $sessions;

   // * Data
   /** The session store (shared across workers). */
   protected Cache $Cache;

   // * Metadata
   /**
    * The allowlist as a set.
    *
    * @var array<string,true>
    */
   private array $allowed = [];
   /** The stamp of the last sweep of this session store, kept across workers. */
   protected Cache $Stamps;
   /** The second this worker last swept, when the stamp cannot be kept. */
   private int $swept = 0;
   /** The logger of the calls that outran their budget, built on the first one. */
   private static null|Logger $Logger = null;
   /**
    * Seconds every renewal grants a session: the TTL — never less than a
    * stream's lease while `GET` streams are enabled, so no request ever
    * shortens what the ticks of an open stream rely on.
    */
   private int $lifetime;


   /**
    * @param RPC\MCP $Server The MCP server core.
    * @param array<int,string> $origins Browser origins allowed to call, as
    *        `scheme://host[:port]` — never derived from the request `Host`.
    * @param null|Cache $Cache The session store; by default a 1 MiB
    *        shared-memory segment of its own, derived from the project context
    *        and effective UID (`shared` driver, prefix qualified via
    *        `Context::qualify('mcp:')`) — never the one
    *        RateLimit or other caches use. Use a Redis-backed Cache when the
    *        workers span hosts.
    * @param int $TTL Seconds a session survives without a request, from 1 to
    *        `Cache::HORIZON` minus 5 (the margin its session index outlives
    *        it by; an open listening stream counts as a request; each renewal
    *        grants at least 15 while `GET` streams are enabled).
    * @param int $body The largest request body accepted, in bytes.
    * @param int $streams Listening streams one session may hold open; `0`
    *        disables the `GET` stream.
    * @param int|float $timeout Seconds a `POST`'s work may stay parked before it
    *        is answered `-32001` (finite, `0` or more); `0` keeps the server
    *        default. It re-arms on every expiry (counted from that expiry),
    *        so no message of a batch runs unbounded. Inside a running deferral a positive
    *        value hands the work off to a nested deferral bounded by it.
    * @param int $sessions Live sessions one authenticated principal may hold
    *        (`0` = unbounded); past it, its oldest session ends. The anonymous
    *        principal is never bounded.
    *
    * @throws InvalidArgumentException An invalid origin or bound.
    */
   public function __construct (
      RPC\MCP $Server,
      array $origins = [],
      null|Cache $Cache = null,
      int $TTL = 3600,
      int $body = 1_048_576,
      int $streams = 1,
      int|float $timeout = 0,
      int $sessions = 0
   )
   {
      // ? Bounds
      if ($TTL < 1 || $body < 1 || $streams < 0) {
         throw new InvalidArgumentException('MCP: TTL and body must be positive and streams not negative.');
      }
      // ! The session index outlives its sessions by MARGIN, within Cache::HORIZON
      $ceiling = Cache::HORIZON - self::MARGIN;
      if ($TTL > $ceiling) {
         throw new InvalidArgumentException("MCP: TTL must be at most {$ceiling} seconds ({$TTL} given).");
      }
      if (is_finite($timeout) === false || $timeout < 0) {
         throw new InvalidArgumentException('MCP: timeout must be a finite number of seconds, 0 or more.');
      }
      if ($sessions < 0) {
         throw new InvalidArgumentException('MCP: sessions must not be negative.');
      }

      // @@ Origins: exact serialized origins only
      $normalized = [];
      foreach ($origins as $origin) {
         $origin = rtrim(strtolower(trim($origin)), '/');
         if (preg_match('#^[a-z][a-z0-9+.-]*://[a-z0-9.\-\[\]:]+$#D', $origin) !== 1) {
            throw new InvalidArgumentException('MCP: each origin must be `scheme://host[:port]`.');
         }
         $normalized[] = $origin;
         $this->allowed[$origin] = true;
      }

      // * Config
      $this->Server = $Server;
      $this->origins = $normalized;
      $this->TTL = $TTL;
      $this->body = $body;
      $this->streams = $streams;
      $this->timeout = $timeout;
      $this->sessions = $sessions;

      // * Data
      $scope = Context::identify();
      if ($scope === '') {
         $scope = defined('BOOTGLY_WORKING_DIR')
            ? (string) constant('BOOTGLY_WORKING_DIR')
            : __DIR__;
      }
      $EUID = function_exists('posix_geteuid') === true
         ? (string) posix_geteuid()
         : '';
      $prefix = Context::qualify('mcp:');
      if ($Cache === null) {
         // ! A segment of its own: a store filled by sessions never fills
         //   the default segment other caches (RateLimit…) share. Small on
         //   purpose: a full segment is visited whole before a store is refused.
         $segment = crc32("bootgly.mcp.sessions\0{$scope}\0{$EUID}") & 0x7fffffff;
         $Cache = new Cache([
            'driver' => 'shared',
            'segment' => $segment > 0 ? $segment : 1,
            'size' => 1_048_576,
            'prefix' => $prefix
         ]);
      }
      $this->Cache = $Cache;

      // * Metadata
      $this->lifetime = $streams > 0 ? max($TTL, self::LEASE) : $TTL;
      // ! One key in a tiny segment of its own, per session store: it never
      //   fills, so a full store can still be throttled across every worker,
      //   and one flooded store never holds back another store's sweep
      $Config = $Cache->Driver->Config;
      $segment = crc32("bootgly.mcp.sweeps\0{$scope}\0{$EUID}\0{$Config->driver}\0{$Config->segment}\0{$Config->prefix}") & 0x7fffffff;
      $this->Stamps = new Cache([
         'driver' => 'shared',
         'segment' => $segment > 0 ? $segment : 1,
         'size' => 65_536,
         'prefix' => $prefix
      ]);
   }

   /**
    * Answer one request to the MCP endpoint (`POST`, `GET` or `DELETE`).
    */
   public function __invoke (Request $Request, Response $Response): Response
   {
      // ? DNS rebinding: a present Origin must be allowlisted
      $origin = $Request->Header->get('Origin');
      if ($origin !== null && isSet($this->allowed[rtrim(strtolower(trim($origin)), '/')]) === false) {
         return $this->refuse($Response, 403, 'Forbidden: origin not allowed');
      }

      // :
      return match ($Request->method) {
         'POST' => $this->receive($Request, $Response),
         'GET' => $this->listen($Request, $Response),
         'DELETE' => $this->terminate($Request, $Response),
         default => $this->refuse($Response, 405, 'Method Not Allowed', [
            'Allow' => $this->streams > 0 ? 'GET, POST, DELETE' : 'POST, DELETE'
         ])
      };
   }

   /**
    * `POST`: one JSON-RPC message or batch.
    */
   private function receive (Request $Request, Response $Response): Response
   {
      // ? JSON only — a form post cannot reach the server core
      $type = strtolower(trim(explode(';', (string) $Request->Header->get('Content-Type'))[0]));
      if ($type !== 'application/json') {
         return $this->refuse($Response, 415, 'Unsupported Media Type: application/json is required');
      }
      // ? Accept: JSON or an event stream
      $mode = $this->negotiate($Request, true);
      if ($mode === '') {
         return $this->refuse($Response, 406, 'Not Acceptable: accept application/json or text/event-stream');
      }

      // !
      $payload = $Request->input;
      // ? Body bound
      if (strlen($payload) > $this->body) {
         return $this->refuse($Response, 413, 'Payload Too Large');
      }
      // ! The body, decoded once — and only when its text can name
      //   `initialize` or, the stateless revision on, that revision (literally
      //   or through a `\u` escape)
      $screened = str_contains($payload, 'initialize')
         || str_contains($payload, '\\u')
         || ($this->Server->stateless && str_contains($payload, 'protocolVersion'));
      $request = $screened ? json_decode($payload, associative: true) : null;
      $parsed = $screened && json_last_error() === JSON_ERROR_NONE;
      $initializing = self::detect($request);
      $principal = $this->identify($Request);

      // ! The era: with the core's stateless revision on, a request that
      //   names it — in its body first, else by its version header when it
      //   carries no session — takes the sessionless path
      $sessionless = $initializing === false
         && $this->Server->stateless
         && (self::find($request) !== null || $this->select($Request));

      // ? A sessionless request: its headers agree with its body
      if ($sessionless) {
         // ! A body the screen left undecoded (its version header chose the path)
         if ($screened === false) {
            $request = json_decode($payload, associative: true);
            $parsed = json_last_error() === JSON_ERROR_NONE;
         }

         if ($this->inspect($Request, $Response, $request, $parsed) === false) {
            return $Response;
         }
      }
      // ? Every request after `initialize` resumes its session
      else if ($initializing === false) {
         $Session = $this->resume($Request, $Response, $principal);
         if ($Session === null) {
            return $Response;
         }
         // ? A batch on a revision that removed batching (`2025-06-18` on)
         if (RPC\JSON::detect($payload) && in_array($Session['revision'], RPC\MCP::BATCHES, true) === false) {
            return $this->refuse(
               $Response,
               400,
               'Invalid Request: this MCP revision does not support JSON-RPC batches',
               error: RPC\JSON::INVALID_REQUEST
            );
         }
      }

      // !
      $work = function (Response $Response, Request $Request) use ($payload, $initializing, $sessionless, $principal, $mode): void {
         // ! No session on the sessionless path: the closures never see a
         //   client's `Mcp-Session-Id`, which nothing here validated
         //   — the cookies a guard parsed (and the snapshot was charged for) kept
         if ($sessionless) {
            $Request->Header->remove('Mcp-Session-Id');
         }

         $answer = $this->Server->handle($payload, $Request);
         // ? A call that outran its budget is answered by the core
         //   (`-32001`), so the server's own boundary never logs it: log it here
         if ($answer !== null && str_contains($answer, '"code":-32001,"message":"Request timed out"')) {
            self::warn($Request, $answer);
         }

         // @ A successful `initialize` opens a session
         if ($initializing && $answer !== null) {
            $decoded = json_decode($answer, associative: true);
            $result = is_array($decoded) ? ($decoded['result'] ?? null) : null;
            $revision = is_array($result) ? ($result['protocolVersion'] ?? null) : null;
            if (is_string($revision)) {
               $id = bin2hex(random_bytes(16));
               // ? A store that cannot hold the session refuses it loudly
               if ($this->store($id, ['principal' => $principal, 'revision' => $revision]) === false) {
                  $this->refuse($Response, 503, 'Service Unavailable: the session store cannot hold a new session');

                  return;
               }
               $Response->Header->set('Mcp-Session-Id', $id);
            }
         }

         // ?: Only notifications came in
         if ($answer === null) {
            $Response->code(202)->send('');

            return;
         }

         // ! The status of a sessionless answer follows its error
         $status = $sessionless ? self::derive($answer) : 200;

         // ?: One event on a stream that ends with it
         if ($mode === 'text/event-stream' && $status === 200) {
            $SSE = $Response->SSE;
            $SSE->heartbeat = 0;
            $SSE->open();
            $SSE->send($answer, event: 'message');
            $SSE->close();

            return;
         }

         // :
         if ($status !== 200) {
            $Response->code($status);
         }
         $Response->Header->set('Content-Type', 'application/json');
         $Response->send($answer);
      };

      // ? Already inside a running deferral (the Request is its snapshot —
      //   behind the deferring `Authentication`)
      $Generation = Cancellation::fetch($Request);
      if ($Generation !== null && $Generation->check() === false) {
         // ?: A budget of its own: hand off to a nested deferral bounded by it
         if ($this->timeout > 0) {
            return $Response->defer($work, $this->timeout);
         }

         // @ The work runs here, under that deferral's budget, with no second
         //   snapshot of the request
         $work($Response, $Request);

         return $Response;
      }

      // : (`0` is the server default)
      return $Response->defer($work, $this->timeout);
   }

   /**
    * `GET`: the listening stream of a session.
    */
   private function listen (Request $Request, Response $Response): Response
   {
      // ? A JSON-only endpoint
      if ($this->streams === 0) {
         return $this->refuse($Response, 405, 'Method Not Allowed', ['Allow' => 'POST, DELETE']);
      }
      // ? Accept: an event stream
      if ($this->negotiate($Request, false) === '') {
         return $this->refuse($Response, 406, 'Not Acceptable: accept text/event-stream');
      }
      // ?
      $Session = $this->resume($Request, $Response, $this->identify($Request));
      if ($Session === null) {
         return $Response;
      }
      $id = $Session['id'];

      // ! This stream's slot: a lease in the session record that every tick
      //   renews, so a stream that ends without its `Close` (a killed worker,
      //   a stopped server, a peer gone silent) frees it within LEASE seconds.
      //   Kept in the session record, it never adds a key to the store.
      $token = bin2hex(random_bytes(8));
      $streams = $this->streams;
      $Claim = static function (array $slots) use ($token, $streams): null|array {
         // ? Streams per session, counted across workers
         if (count($slots) >= $streams) {
            return null;
         }
         $slots[$token] = time() + self::LEASE;

         // :
         return $slots;
      };
      try {
         $claimed = $this->update($id, $Claim);
      }
      catch (RuntimeException) {
         // ? A full store with nothing to sweep
         if ($this->sweep() === false) {
            return $this->refuse($Response, 503, 'Service Unavailable: the session store cannot hold a new stream');
         }

         // @ Swept: tried once more
         try {
            $claimed = $this->update($id, $Claim);
         }
         catch (RuntimeException) {
            return $this->refuse($Response, 503, 'Service Unavailable: the session store cannot hold a new stream');
         }
      }
      // ? The session ended meanwhile
      if ($claimed === null) {
         return $this->refuse($Response, 404, 'Not Found: session not found');
      }
      // ? Every slot is taken
      if ($claimed === false) {
         return $this->refuse($Response, 409, 'Conflict: too many open streams for this session');
      }

      // @ Heartbeats until the client leaves or the session ends
      $Release = function () use ($id, $token): void {
         try {
            $this->update($id, static function (array $slots) use ($token): null|array {
               // ? Already lapsed
               if (isSet($slots[$token]) === false) {
                  return null;
               }
               unset($slots[$token]);

               // :
               return $slots;
            });
         }
         catch (RuntimeException) {
            // ? A shrinking record always fits; the lease frees the slot anyway
         }
      };
      $SSE = $Response->SSE;
      $SSE->open(
         Tick: function (SSE $SSE) use ($id, $token): void {
            try {
               $kept = $this->update($id, static function (array $slots) use ($token): array {
                  // @ Renew the lease — and count itself again if a stall let it lapse
                  $slots[$token] = time() + self::LEASE;

                  // :
                  return $slots;
               });
            }
            catch (RuntimeException) {
               // ? A full store: try again at the next tick
               return;
            }
            // ? The session ended (DELETE) or expired
            if ($kept === null) {
               $SSE->close();
            }
         },
         interval: self::INTERVAL,
         Close: $Release
      );
      // ? The stream never opened (HTTP/1.0 is answered 505, a cancelled
      //   exchange gets nothing): no `Close` will free the slot
      if ($SSE->opened === false) {
         $Release();
      }

      // :
      return $Response;
   }

   /**
    * `DELETE`: the client ends its session.
    */
   private function terminate (Request $Request, Response $Response): Response
   {
      // ?
      $principal = $this->identify($Request);
      $Session = $this->resume($Request, $Response, $principal);
      if ($Session === null) {
         return $Response;
      }
      $id = $Session['id'];

      // @
      $this->Cache->delete("session:{$id}");
      // @ Out of its principal's index — best effort: a stale id is pruned at
      //   the next mint
      if ($this->sessions > 0 && $principal !== self::ANONYMOUS) {
         $key = "principal:{$principal}:{$this->lifetime}";
         try {
            $stored = $this->Cache->fetch($key);
            if (is_array($stored) && in_array($id, $stored, true)) {
               $listed = [];
               // @@
               foreach ($stored as $listedId) {
                  if (is_string($listedId) && $listedId !== $id) {
                     $listed[] = $listedId;
                  }
               }
               $this->Cache->swap($key, $stored, $listed, $this->lifetime + self::MARGIN);
            }
         }
         catch (RuntimeException) {
            // ? The store refused: the next mint prunes the ended session
         }
      }

      // :
      return $Response->code(204)->send('');
   }

   /**
    * The session a request names, renewed — its id and the revision agreed at
    * `initialize` — or null once the refusal was written (`400` missing id or
    * revision mismatch, `404` unknown session).
    *
    * @return null|array{id:string,revision:string}
    */
   private function resume (Request $Request, Response $Response, string $principal): null|array
   {
      // !
      $id = $Request->Header->get('Mcp-Session-Id');

      // ?
      if ($id === null || $id === '') {
         $this->refuse($Response, 400, 'Bad Request: Mcp-Session-Id header is required');

         return null;
      }
      // ? Only an id this transport could have issued reaches the store
      $record = preg_match('/^[0-9a-f]{32}$/D', $id) === 1
         ? $this->Cache->fetch("session:{$id}")
         : null;
      // ? Unknown, ended, expired — or another principal's, or a capped
      //   session whose index this route does not keep (another session
      //   lifetime): renewed here, it would outlive the index counting it
      $index = is_array($record) ? ($record['index'] ?? null) : null;
      if (
         is_array($record) === false
         || is_string($record['principal'] ?? null) === false
         || hash_equals($record['principal'], $principal) === false
         || ($index !== null && $index !== "principal:{$principal}:{$this->lifetime}")
      ) {
         $this->refuse($Response, 404, 'Not Found: session not found');

         return null;
      }
      // ? The revision agreed at `initialize`
      $version = $Request->Header->get('MCP-Protocol-Version');
      if ($version !== null && $version !== ($record['revision'] ?? null)) {
         $this->refuse($Response, 400, 'Bad Request: unsupported MCP-Protocol-Version');

         return null;
      }

      // @ Sliding idle expiry — the index of a capped session first, so it
      //   never lapses under a session it lists
      if (is_string($index)) {
         $this->Cache->renew($index, $this->lifetime + self::MARGIN);
      }
      $this->Cache->renew("session:{$id}", $this->lifetime);

      // !
      $revision = $record['revision'] ?? null;

      // :
      return ['id' => $id, 'revision' => is_string($revision) ? $revision : ''];
   }

   /**
    * Whether a `POST` whose body does not name the stateless revision takes
    * the sessionless path all the same (the core's stateless revision on):
    * sent without a session, its `MCP-Protocol-Version` is not a session
    * revision.
    */
   private function select (Request $Request): bool
   {
      // !
      $version = $Request->Header->get('MCP-Protocol-Version');

      // :
      return $version !== null
         && $Request->Header->get('Mcp-Session-Id') === null
         && in_array($version, RPC\MCP::VERSIONS, true) === false;
   }

   /**
    * Check a sessionless request before its dispatch: one request object
    * whose headers agree with its body and whose `_meta` names a stateless
    * revision and the client capabilities — true when it may be dispatched,
    * false once the refusal (`400`, with the request's id) was written. A
    * notification (`notifications/*`, no id) needs no header, but a header it
    * sends must agree with its body; any other message without an id is
    * refused.
    *
    * @param mixed $request The decoded body.
    * @param bool $parsed Whether the body decoded as JSON.
    */
   private function inspect (Request $Request, Response $Response, mixed $request, bool $parsed): bool
   {
      // ? Not JSON
      if ($parsed === false) {
         $this->refuse($Response, 400, 'Parse error', error: RPC\JSON::PARSE_ERROR);

         return false;
      }
      // ? Not one request object (a batch included)
      if (is_array($request) === false || ($request !== [] && array_is_list($request))) {
         $this->refuse($Response, 400, 'Invalid Request: the body must be one JSON-RPC request', error: RPC\JSON::INVALID_REQUEST);

         return false;
      }

      // !
      $id = $request['id'] ?? null;
      $id = is_int($id) || is_float($id) || is_string($id) ? $id : null;
      $method = $request['method'] ?? null;
      $notification = array_key_exists('id', $request) === false;
      $Refuse = function (int $error, string $message, mixed $data = null) use ($Response, $id): bool {
         $this->refuse($Response, 400, $message, error: $error, id: $id, data: $data);

         return false;
      };

      // ? Without an id, only a notification
      if ($notification && (is_string($method) === false || str_starts_with($method, 'notifications/') === false)) {
         return $Refuse(RPC\JSON::INVALID_REQUEST, 'Invalid Request: a request without an id must be a notification');
      }
      // ? Each standard header once
      $fields = $Request->headers;
      foreach (['MCP-Protocol-Version', 'Mcp-Method', 'Mcp-Name'] as $name) {
         if (is_array($fields[strtolower($name)] ?? null)) {
            return $Refuse(RPC\MCP::HEADER_MISMATCH, "Header mismatch: {$name} is repeated");
         }
      }
      // ? The revision: in the header (a request's is required), the same as
      //   in the body, a stateless one
      $version = $Request->Header->get('MCP-Protocol-Version');
      if ($version === null && $notification === false) {
         return $Refuse(RPC\MCP::HEADER_MISMATCH, 'Header mismatch: MCP-Protocol-Version is required');
      }
      if ($version !== null && preg_match(self::VISIBLE, $version) !== 1) {
         return $Refuse(RPC\MCP::HEADER_MISMATCH, 'Header mismatch: MCP-Protocol-Version is malformed');
      }
      $meta = self::find($request);
      if ($meta !== null && $version !== null && $meta[self::REVISION] !== $version) {
         return $Refuse(RPC\MCP::HEADER_MISMATCH, 'Header mismatch: MCP-Protocol-Version does not match the request body');
      }
      $revision = $version ?? $meta[self::REVISION] ?? null;
      if ($revision !== null && in_array($revision, RPC\MCP::STATELESS, true) === false) {
         return $Refuse(RPC\MCP::UNSUPPORTED_VERSION, 'Unsupported protocol version', [
            'supported' => RPC\MCP::STATELESS,
            'requested' => $revision
         ]);
      }
      // ? The request metadata
      if ($meta === null) {
         return $Refuse(RPC\JSON::INVALID_PARAMS, 'Invalid params: _meta io.modelcontextprotocol/protocolVersion is required');
      }
      $capabilities = $meta[self::CAPABILITIES] ?? null;
      // (an empty JSON array decodes like `{}` and passes as no capabilities)
      if (is_array($capabilities) === false || ($capabilities !== [] && array_is_list($capabilities))) {
         return $Refuse(RPC\JSON::INVALID_PARAMS, 'Invalid params: _meta io.modelcontextprotocol/clientCapabilities (object) is required');
      }
      // ? The method (a request's header is required)
      $header = $Request->Header->get('Mcp-Method');
      if ($header === null && $notification === false) {
         return $Refuse(RPC\MCP::HEADER_MISMATCH, 'Header mismatch: Mcp-Method is required');
      }
      if ($header !== null && (preg_match(self::VISIBLE, $header) !== 1 || $header !== $method)) {
         return $Refuse(RPC\MCP::HEADER_MISMATCH, 'Header mismatch: Mcp-Method does not match the request body');
      }
      // ? The name, for the methods that mirror one (any other `Mcp-Name` is not compared)
      $field = self::NAMES[$method] ?? null;
      if ($field !== null) {
         $header = $Request->Header->get('Mcp-Name');
         if ($header === null) {
            return $Refuse(RPC\MCP::HEADER_MISMATCH, 'Header mismatch: Mcp-Name is required');
         }
         $name = self::decode($header);
         if ($name === false) {
            return $Refuse(RPC\MCP::HEADER_MISMATCH, 'Header mismatch: Mcp-Name is malformed');
         }
         $params = $request['params'] ?? null;
         if ($name !== (is_array($params) ? ($params[$field] ?? null) : null)) {
            return $Refuse(RPC\MCP::HEADER_MISMATCH, 'Header mismatch: Mcp-Name does not match the request body');
         }
      }

      // :
      return true;
   }

   /**
    * Change the open streams recorded in a session. `$Change` receives the
    * live slots (token => lease expiry, lapsed ones left out) and returns the
    * new set, or null to leave the record as it is. The record is swapped
    * only if no other worker changed it meanwhile (it is then read again, up
    * to three times), and the swap renews the session like a request does: a
    * stream opening, ticking or closing is activity of the session, and a
    * renewal by a request landing meanwhile is never undone. A bounded
    * principal's index is renewed with it.
    *
    * @param Closure(array<string,int>):(null|array<string,int>) $Change
    *
    * @return null|bool Null when the session is gone; whether the record changed.
    *
    * @throws RuntimeException The store cannot hold a grown record.
    */
   private function update (string $id, Closure $Change): null|bool
   {
      // !
      $key = "session:{$id}";

      // @@ Until the swap lands
      for ($attempt = 0; $attempt < 3; $attempt++) {
         $record = $this->Cache->fetch($key);
         // ? Ended or expired
         if (is_array($record) === false) {
            return null;
         }

         // ! The live slots
         $now = time();
         $slots = [];
         $stored = $record['streams'] ?? [];
         if (is_array($stored)) {
            // @@
            foreach ($stored as $token => $expiry) {
               if (is_int($expiry) && $expiry > $now) {
                  $slots[(string) $token] = $expiry;
               }
            }
         }

         // @
         $slots = $Change($slots);
         // ?: Nothing to change
         if ($slots === null) {
            return false;
         }
         $next = $record;
         $next['streams'] = $slots;
         // ?: Swapped
         if ($this->Cache->swap($key, $record, $next, $this->lifetime)) {
            // @ The principal's index lives as long as the sessions it lists —
            //   best effort: the record already changed
            $index = $record['index'] ?? null;
            if (is_string($index)) {
               try {
                  $this->Cache->renew($index, $this->lifetime + self::MARGIN);
               }
               catch (RuntimeException) {
                  // ? Renewed again at the session's next activity
               }
            }

            return true;
         }
      }

      // : Changed by other workers every time
      return false;
   }

   /**
    * The answer form the client's `Accept` prefers: `application/json`
    * (only when `$JSON` — a `POST`), `text/event-stream`, or `''` when it
    * accepts neither. A `POST` over HTTP/1.0 cannot stream its answer, so it
    * is answered JSON or refused.
    */
   private function negotiate (Request $Request, bool $JSON): string
   {
      // !
      $streamable = $JSON === false || $Request->protocol !== 'HTTP/1.0';

      // ?: No Accept accepts anything
      if (trim((string) $Request->Header->get('Accept')) === '') {
         return $JSON ? 'application/json' : 'text/event-stream';
      }

      // ! Acceptable types by preference (`q=0` already left out)
      $types = $Request->types;

      // @@ In the client's order of preference
      foreach ($types as $type) {
         $type = strtolower($type);
         if ($JSON && in_array($type, ['application/json', 'application/*', '*/*'], true)) {
            return 'application/json';
         }
         if ($streamable && in_array($type, ['text/event-stream', 'text/*', '*/*'], true)) {
            return 'text/event-stream';
         }
      }

      // :
      return '';
   }

   /**
    * Store a new session with a provisional lifetime (its first resumed
    * request extends it to the TTL). A full store is swept of expired
    * sessions and tried once more. With `sessions` on, a bounded principal's
    * session then joins its index — or is deleted again when it cannot
    * (fail closed: never over the bound); its record names that index, so
    * only routes keeping it serve the session.
    *
    * @param array{principal:string,revision:string} $record
    */
   private function store (string $id, array $record): bool
   {
      // !
      $key = "session:{$id}";
      $TTL = min($this->TTL, self::PROVISIONAL);
      $bounded = $this->sessions > 0 && $record['principal'] !== self::ANONYMOUS;
      // ! A capped session names the index that counts it
      if ($bounded) {
         $record['index'] = "principal:{$record['principal']}:{$this->lifetime}";
      }

      try {
         $created = $this->Cache->create($key, $record, $TTL);
      }
      catch (RuntimeException) {
         // ? Nothing swept
         if ($this->sweep() === false) {
            return false;
         }

         try {
            $created = $this->Cache->create($key, $record, $TTL);
         }
         catch (RuntimeException) {
            return false;
         }
      }
      // ?: Not stored, or not bounded
      if ($created === false || $bounded === false) {
         return $created;
      }

      // @ Into the principal's index — or out of the store again
      $indexed = false;
      try {
         $indexed = $this->index($id, $record['principal']);
      }
      catch (RuntimeException) {
         // ? The store failed a read, a check or a delete: refused as full
      }
      finally {
         if ($indexed === false) {
            try {
               $this->Cache->delete($key);
            }
            catch (RuntimeException) {
               // ? Its provisional lifetime ends it
            }
         }
      }

      // :
      return $indexed;
   }

   /**
    * Add a new session to its principal's index — the principal's session ids
    * in the order their compare-and-swap landed, so the first live one is the
    * oldest — ending the oldest sessions the bound leaves no room for. A
    * changed index is read again (three attempts); a full store is swept once.
    *
    * At most `sessions` existence checks per mint prune the ids of sessions
    * that ended; an id left unchecked counts as live (ending it is harmless).
    *
    * @return bool Whether the index lists the new session.
    */
   private function index (string $id, string $principal): bool
   {
      // !
      $key = "principal:{$principal}:{$this->lifetime}";
      $TTL = $this->lifetime + self::MARGIN;
      $checks = $this->sessions;
      /** @var array<string,bool> $live */
      $live = [];
      $swept = false;

      // @@ Until the swap lands
      for ($attempt = 0; $attempt < 3; $attempt++) {
         $stored = $this->Cache->fetch($key);
         // ?: Already listed — an earlier write landed though its answer was lost
         if (is_array($stored) && in_array($id, $stored, true)) {
            return true;
         }

         // ! The listed ids, oldest first — without the ones this mint
         //   already found ended or ended itself (a retry re-reads them)
         $listed = [];
         if (is_array($stored)) {
            // @@
            foreach ($stored as $listedId) {
               if (is_string($listedId) && ($live[$listedId] ?? true)) {
                  $listed[] = $listedId;
               }
            }
         }
         // @ Prune the ended sessions once the bound is reached
         if (count($listed) >= $this->sessions) {
            $kept = [];
            // @@
            foreach ($listed as $listedId) {
               if (isSet($live[$listedId]) === false) {
                  $live[$listedId] = $checks > 0
                     ? $this->Cache->check("session:{$listedId}")
                     : true;
                  $checks--;
               }
               if ($live[$listedId]) {
                  $kept[] = $listedId;
               }
            }
            $listed = $kept;
         }
         // @ End the oldest sessions the new one has no room beside
         $excess = count($listed) - $this->sessions + 1;
         // @@
         for ($index = 0; $index < $excess; $index++) {
            $this->Cache->delete("session:{$listed[$index]}");
            $live[$listed[$index]] = false;
         }
         $next = [];
         // @@
         foreach ($listed as $index => $listedId) {
            if ($index >= $excess) {
               $next[] = $listedId;
            }
         }
         $next[] = $id;

         try {
            $landed = $stored === null
               ? $this->Cache->create($key, $next, $TTL)
               : $this->Cache->swap($key, $stored, $next, $TTL);
         }
         catch (RuntimeException) {
            // ? A full store with nothing to sweep, or swept already
            if ($swept || $this->sweep() === false) {
               return false;
            }
            $swept = true;

            continue;
         }
         // ?: Swapped
         if ($landed) {
            return true;
         }
      }

      // : Changed by other mints every time
      return false;
   }

   /**
    * Sweep the expired sessions out of a full store — by one worker at most
    * once every SWEEP seconds, since a sweep visits every session.
    *
    * @return bool Whether any session was swept (room to try again).
    */
   private function sweep (): bool
   {
      try {
         // ? Another worker swept within SWEEP seconds
         if ($this->stamp() === false) {
            return false;
         }

         // :
         return $this->Cache->purge() > 0;
      }
      catch (RuntimeException) {
         return false;
      }
   }

   /**
    * Take the turn to sweep the session store: true for one worker every
    * SWEEP seconds. A stamp that cannot be kept (its segment refused)
    * throttles this worker alone instead of never sweeping again.
    */
   private function stamp (): bool
   {
      try {
         // :
         return $this->Stamps->create('sweep', true, self::SWEEP);
      }
      catch (RuntimeException) {
         // ! This worker's own turn
         $now = time();
         // ?: Swept within SWEEP seconds
         if ($now - $this->swept < self::SWEEP) {
            return false;
         }
         $this->swept = $now;

         // :
         return true;
      }
   }

   /**
    * The fingerprint of the authenticated principal a session is bound to:
    * `Request->identity` as an `Identity` with a non-empty id, a non-empty
    * string or an int; none (`null`) = anonymous.
    *
    * A user row — an array with an `id` key, or another object with a public
    * `id` property — binds by that id when it is a non-empty string or an
    * int: as an `Identity` with that id would, an int id as that int (so `7`
    * and `"7"` stay two principals).
    *
    * Any other identity — an empty string, `true`, a float, an array or
    * object without such an id, an `Identity` with an empty id — is a wiring
    * error of the guard that exposed it, not a client error: it is refused
    * before any session is opened or resumed (answered `500`).
    *
    * @throws LogicException When the identity cannot name a principal.
    */
   private function identify (Request $Request): string
   {
      // !
      $identity = $Request->identity;
      // ! A user row's id: an array's `id` key, another object's public
      //   `id` property — never one a magic accessor makes up
      $id = match (true) {
         is_array($identity) => $identity['id'] ?? null,
         is_object($identity) && $identity instanceof Identity === false => get_object_vars($identity)['id'] ?? null,
         default => null
      };

      $principal = match (true) {
         $identity === null => 'anonymous',
         $identity instanceof Identity && $identity->id !== '' => "identity:{$identity->id}",
         is_string($identity) && $identity !== '' => "value:{$identity}",
         // ? An int is tagged apart: `7` and `"7"` are two principals
         is_int($identity) => "int:{$identity}",
         // ? A user row binds as an `Identity` with its id would — an int id
         //   as that int
         is_string($id) && $id !== '' => "identity:{$id}",
         is_int($id) => "int:{$id}",
         default => null
      };
      // ? Only the identity's type is named — never its value (it may carry
      //   personal data or claims, and the message reaches logs)
      if ($principal === null) {
         $type = get_debug_type($identity);
         $type = match (true) {
            $identity instanceof Identity => 'an Identity with an empty id',
            is_array($identity), is_object($identity) => "{$type} without such an id",
            default => $type
         };

         throw new LogicException(
            "MCP sessions bind to an Identity with an id, a non-empty string, an int, or an array or object whose id is a non-empty string or an int; the request identity is {$type}."
         );
      }

      // :
      return hash('sha256', $principal);
   }

   /**
    * Write a transport refusal: the status and a JSON-RPC error — the
    * transport's own code without id, unless a sessionless refusal names its
    * code, the request's id and the error data.
    *
    * @param array<string,string> $headers
    */
   private function refuse (
      Response $Response,
      int $code,
      string $message,
      array $headers = [],
      int $error = self::TRANSPORT_ERROR,
      null|int|float|string $id = null,
      mixed $data = null
   ): Response
   {
      // @
      foreach ($headers as $name => $value) {
         $Response->Header->set($name, $value);
      }
      $Response->Header->set('Content-Type', 'application/json');
      $Error = ['code' => $error, 'message' => $message];
      if ($data !== null) {
         $Error['data'] = $data;
      }

      // :
      return $Response->code($code)->send((string) json_encode([
         'jsonrpc' => '2.0',
         'id' => $id,
         'error' => $Error
      ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
   }

   /**
    * Log each call of an answer that outran its time budget (`-32001 Request
    * timed out`, the budget in `data.timeout`), as the server logs a deferral
    * its budget ended. The request target is logged without its query.
    */
   private static function warn (Request $Request, string $answer): void
   {
      // !
      $decoded = json_decode($answer, associative: true);
      $answers = is_array($decoded) && array_is_list($decoded) ? $decoded : [$decoded];
      $URI = $Request->URI;
      $query = strpos($URI, '?');
      $context = [
         'method' => $Request->method,
         'URI' => $query === false ? $URI : substr($URI, 0, $query)
      ];

      // @@
      foreach ($answers as $entry) {
         $error = is_array($entry) ? ($entry['error'] ?? null) : null;
         // ? Not a timed-out call
         if (is_array($error) === false || ($error['code'] ?? null) !== RPC\JSON::REQUEST_TIMEOUT) {
            continue;
         }
         $data = $error['data'] ?? null;
         $timeout = is_array($data) ? ($data['timeout'] ?? null) : null;
         if (is_int($timeout) === false && is_float($timeout) === false) {
            continue;
         }

         self::$Logger ??= new Logger(channel: self::class, global: true);
         self::$Logger->log(
            warning: "MCP call timed out after {$timeout}s.@.;",
            context: $context
         );
      }
   }

   /**
    * The status of a sessionless answer, from its error: `400` for a header
    * mismatch, a missing client capability or an unsupported revision, `404`
    * for an unknown method, `200` otherwise.
    */
   private static function derive (string $answer): int
   {
      // ?: Cheap screen: no error object
      if (str_contains($answer, '"error"') === false) {
         return 200;
      }

      // !
      $decoded = json_decode($answer, associative: true);
      $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;

      // :
      return match (is_array($error) ? ($error['code'] ?? null) : null) {
         RPC\MCP::HEADER_MISMATCH, RPC\MCP::MISSING_CAPABILITY, RPC\MCP::UNSUPPORTED_VERSION => 400,
         RPC\JSON::METHOD_NOT_FOUND => 404,
         default => 200
      };
   }

   /**
    * An `Mcp-Name` header value as the client meant it — plain, or decoded
    * from the exact-case `=?base64?…?=` form — or false when it carries
    * characters a header value may not, or invalid Base64.
    */
   private static function decode (string $value): false|string
   {
      // ? Visible ASCII, spaces and tabs only
      if (preg_match(self::VISIBLE, $value) !== 1) {
         return false;
      }
      // ?: Plain
      if (strlen($value) < 11 || str_starts_with($value, '=?base64?') === false || str_ends_with($value, '?=') === false) {
         return $value;
      }

      // :
      return base64_decode(substr($value, 9, -2), true);
   }

   /**
    * The `_meta` of a stateless request — a request object whose `params._meta`
    * carries the revision key — or null.
    *
    * @return null|array<int|string,mixed>
    */
   private static function find (mixed $request): null|array
   {
      // !
      $params = is_array($request) ? ($request['params'] ?? null) : null;
      $meta = is_array($params) ? ($params['_meta'] ?? null) : null;

      // :
      return is_array($meta) && array_key_exists(self::REVISION, $meta) ? $meta : null;
   }

   /**
    * Whether a decoded body is one `initialize` request (a batch never is:
    * the server core refuses `initialize` inside one).
    */
   private static function detect (mixed $request): bool
   {
      // :
      return is_array($request)
         && array_is_list($request) === false
         && ($request['method'] ?? null) === 'initialize';
   }
}
