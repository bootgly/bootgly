<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC;


use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_INT_MAX;
use function abs;
use function array_is_list;
use function array_key_exists;
use function array_key_first;
use function base64_encode;
use function bin2hex;
use function count;
use function hrtime;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function random_bytes;
use function str_replace;
use function strlen;
use function strtolower;
use function substr;
use Closure;
use InvalidArgumentException;
use JsonException;
use LogicException;
use SensitiveParameter;
use stdClass;
use Throwable;
use WeakMap;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\API\RPC\MCP_Client\Exchange;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\API\RPC\MCP_Client\Rejection;
use Bootgly\API\RPC\MCP_Client\Reply;
use Bootgly\API\RPC\MCP_Client\Transport;


/**
 * Model Context Protocol client, transport-independent: it lists and calls the
 * tools of another MCP server over a `MCP_Client\Transport` — Streamable HTTP
 * (`WPI\Nodes\MCP_Client_CLI`) or stdio (`CLI\MCP\Client`).
 *
 * ```php
 * $Client = new MCP_Client(new MCP_Client_CLI('https://engine.example.com/mcp'), name: 'App', version: '1.0.0');
 * $result = $Client->call('render', ['scene' => 42]);
 * $data = $result['structuredContent'] ?? null;
 * ```
 *
 * Both eras: the first request probes `server/discover` (revision
 * `2026-07-28`, stateless); a server that answers it is called without a
 * session, every request carrying its revision, capabilities and client info
 * in `_meta`; any other answer (as the transport's rules read it) falls back to
 * `initialize` with the newest of `MCP::VERSIONS` and a session. The verdict
 * is cached per worker by `Transport->peer` (bounded), so a client built per
 * request does not probe every time; a legacy session is never shared
 * between two clients. One era per client.
 *
 * Results are returned decoded as associative arrays (`{}` and `[]` read the
 * same — the raw JSON stays on the transport's `Reply`). A JSON-RPC error from
 * the server raises `MCP_Client\Rejection`; any other failure raises
 * `MCP_Client\Failure` (carrying `$retryAfter` when the server sent a
 * `Retry-After` header — the client reports it and never retries automatically).
 *
 * Minimal on purpose: no subscriptions, sampling, elicitation, roots or
 * logging; `input_required` is followed only with its `requestState`;
 * `structuredContent` is not validated against the tool's `outputSchema`.
 */
final class MCP_Client
{
   use Redactable;


   /** Seconds the era probe waits on stdio before falling back to `initialize`. */
   public const int PROBE = 5;
   /** Seconds a cancellation may take to send. */
   public const int CANCEL = 1;
   /** Most times an `input_required` answer is resent with its `requestState`. */
   public const int RESENDS = 3;
   /** Most tools `walk()` collects. */
   public const int TOOLS = 10_000;
   /** Most bytes of answers `walk()` reads. */
   public const int BYTES = 67_108_864;
   /** Most eras one worker keeps cached, by peer. */
   private const int ERAS = 256;
   /** The request `_meta` key naming the revision. */
   private const string REVISION = 'io.modelcontextprotocol/protocolVersion';
   /** The request `_meta` key carrying the client's capabilities. */
   private const string CAPABILITIES = 'io.modelcontextprotocol/clientCapabilities';
   /** The request `_meta` key carrying the client's identity. */
   private const string INFO = 'io.modelcontextprotocol/clientInfo';
   /** A valid `Mcp-Session-Id`: visible ASCII, at most 256 bytes. */
   private const string SESSION = '/^[\x21-\x7E]{1,256}$/D';
   /** The flags every message is encoded with. */
   private const int ENCODING = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

   // * Config
   /** The wire this client speaks over. */
   public private(set) Transport $Transport;
   /** The client name the server is told (`clientInfo.name`). */
   public private(set) string $name;
   /** The client version the server is told (`clientInfo.version`). */
   public private(set) string $version;

   // * Data
   /** `fn (Failure $Failure): void` — told of what the client leaves out or skips. */
   private null|Closure $Reporter;

   // * Metadata
   /**
    * The verdict of each peer's era probe, by `Transport->peer`: the revision
    * agreed (stateless or legacy). Per worker, bounded.
    *
    * @var array<string,string>
    */
   private static array $eras = [];
   /**
    * The transports already serving a client: one client per transport, for
    * the transport's life — the ids, the legacy session and the late answers
    * a timeout leaves on the wire belong to one client.
    *
    * @var null|WeakMap<Transport,true>
    */
   private static null|WeakMap $Transports = null;
   /** The protocol revision agreed with the server; null before the first request. */
   public private(set) null|string $revision = null;
   /** Whether the server is spoken to in the stateless era (`MCP::STATELESS`). */
   public bool $stateless {
      get => $this->revision !== null && in_array($this->revision, MCP::STATELESS, true);
   }
   /** The legacy session id (HTTP); null without one. */
   #[Secret]
   private null|string $session = null;
   /** Whether the legacy session is open (`initialize` answered, `notifications/initialized` sent). */
   private bool $opened = false;
   /** The transport generation the legacy session was opened on. */
   private int $generation = 0;
   /** The last request id used: ids are never reused. */
   private int $id = 0;
   /** The size, in bytes, of the last answer read. */
   private int $size = 0;
   /**
    * The `x-mcp-header` annotations of the tools last listed (HTTP, stateless):
    * tool name → header name → the argument's path.
    *
    * @var array<string,array<string,array<int,string>>>
    */
   private array $annotations = [];


   /**
    * @param Transport $Transport The wire: `WPI\Nodes\MCP_Client_CLI` (HTTP) or `CLI\MCP\Client` (stdio).
    * @param string $name The client name (`clientInfo.name`).
    * @param string $version The client version (`clientInfo.version`).
    * @param null|Closure $Reporter `fn (Failure $Failure): void` — told of each tool left out of a
    *        listing (an invalid `x-mcp-header` annotation). What it throws is dropped.
    *
    * @throws LogicException The transport already serves another client (keep that client instead).
    */
   public function __construct (Transport $Transport, string $name, string $version, null|Closure $Reporter = null)
   {
      // ? One client per transport: a second one would share its ids, its
      //   legacy session and the late answers of its timeouts
      self::$Transports ??= new WeakMap;
      if (isset(self::$Transports[$Transport])) {
         throw new LogicException('MCP client: the transport already serves another client — keep that client, or build a new transport.');
      }
      self::$Transports[$Transport] = true;

      // * Config
      $this->Transport = $Transport;
      $this->name = $name;
      $this->version = $version;

      // * Data
      $this->Reporter = $Reporter;
   }

   /**
    * A copy would serve the same transport — its ids, its legacy session and
    * the late answers of its timeouts — so none is made.
    *
    * @throws LogicException Always: build a new transport and a new client instead.
    */
   public function __clone (): void
   {
      throw new LogicException('MCP client: a client is never copied — build a new transport and a new client.');
   }

   /**
    * One page of the server's tools (`tools/list`).
    *
    * @param null|string $cursor The `nextCursor` of the previous page; null for the first page.
    *        An empty string is a cursor too, not the end.
    *
    * @return array<string,mixed> The result as sent (`tools`, `nextCursor` when more pages
    *         follow), without the tools whose `x-mcp-header` annotations are invalid (reported).
    *
    * @throws Rejection The server answered an error.
    * @throws Failure A transport, protocol, authentication or version failure.
    */
   public function list (null|string $cursor = null): array
   {
      // !
      $params = $cursor === null ? [] : ['cursor' => $cursor];

      // @
      $result = $this->ask('tools/list', $params);
      $tools = $result['tools'] ?? null;
      if (is_array($tools) === false || ($tools !== [] && array_is_list($tools) === false)) {
         throw new Failure(Kinds::Protocol, 'MCP client: the tools/list result has no tools list.');
      }

      // ? The annotations matter only where the headers are sent
      if ($this->Transport->HTTP === false || $this->stateless === false) {
         return $result;
      }
      // ! A first page starts the annotations over
      if ($cursor === null) {
         $this->annotations = [];
      }

      // @@ Keep each tool's annotations; leave out a tool whose annotations are invalid
      $kept = [];
      foreach ($tools as $tool) {
         $name = is_array($tool) ? ($tool['name'] ?? null) : null;
         $headers = is_array($tool) ? self::annotate($tool['inputSchema'] ?? null) : null;
         if (is_string($name) === false || $headers === null) {
            $label = is_string($name) ? $name : '?';
            $this->report(new Failure(
               Kinds::Protocol,
               "MCP client: the tool '{$label}' has an invalid x-mcp-header annotation: left out."
            ));

            continue;
         }

         if ($headers === []) {
            unset($this->annotations[$name]);
         }
         else {
            $this->annotations[$name] = $headers;
         }
         $kept[] = $tool;
      }
      $result['tools'] = $kept;

      // :
      return $result;
   }

   /**
    * Every tool of the server: `list()` page after page, until a page has no
    * `nextCursor`.
    *
    * @return list<array<mixed>> The tools.
    *
    * @throws Rejection The server answered an error.
    * @throws Failure A transport, protocol, authentication or version failure —
    *         `Protocol` past `MCP_Client::TOOLS` tools, `MCP_Client::BYTES` bytes of answers
    *         or as many pages as tools allowed.
    */
   public function walk (): array
   {
      // !
      $tools = [];
      $bytes = 0;
      $pages = 0;
      $cursor = null;

      // @@
      do {
         $result = $this->list($cursor);
         $bytes += $this->size;
         $pages++;
         $page = $result['tools'] ?? [];
         foreach (is_array($page) ? $page : [] as $tool) {
            if (is_array($tool)) {
               $tools[] = $tool;
            }
         }
         if (count($tools) > self::TOOLS || $bytes > self::BYTES || $pages > self::TOOLS) {
            throw new Failure(Kinds::Protocol, 'MCP client: the tools listing is past its bounds ('
               . self::TOOLS . ' tools, ' . self::BYTES . ' bytes).');
         }

         $next = $result['nextCursor'] ?? null;
         $cursor = is_string($next) ? $next : null;
      } while ($cursor !== null);

      // :
      return $tools;
   }

   /**
    * Call a tool (`tools/call`) and return its result untouched: `content`,
    * `structuredContent`, `isError`… A tool failure is a result with
    * `isError: true`, never an exception.
    *
    * @param string $name The tool name.
    * @param array<mixed> $arguments The tool arguments, an object on the wire even when
    *        empty (a nested empty object: `new stdClass`).
    *
    * @return array<string,mixed> The result, decoded.
    *
    * @throws InvalidArgumentException An empty name, a list of arguments, or an annotated
    *         argument that cannot be a header (not a string, an integer in the safe range or
    *         a boolean).
    * @throws JsonException Arguments JSON cannot encode.
    * @throws Rejection The server answered an error.
    * @throws Failure A transport, protocol, authentication or version failure.
    */
   public function call (string $name, array $arguments = []): array
   {
      // ?
      if ($name === '') {
         throw new InvalidArgumentException('MCP client: the tool name cannot be empty.');
      }
      if ($arguments !== [] && array_is_list($arguments)) {
         throw new InvalidArgumentException('MCP client: the tool arguments must be an object, not a list.');
      }

      // :
      return $this->ask('tools/call', ['name' => $name, 'arguments' => $arguments === [] ? new stdClass : $arguments]);
   }

   /**
    * End the conversation: the transport closes the legacy session (HTTP
    * `DELETE`) or the server process (stdio). The client keeps its era; a
    * later call opens a new session.
    */
   public function close (): void
   {
      // @
      try {
         $this->Transport->close();
      }
      finally {
         $this->session = null;
         $this->opened = false;
      }
   }

   /**
    * The value an `Mcp-Name` or `Mcp-Param-*` header carries: the value as it
    * is when every byte is visible ASCII or a space, it neither starts nor ends
    * with a space and it does not look like the Base64 sentinel; otherwise
    * `=?base64?` + Base64 + `?=`.
    */
   private static function encode (string $value): string
   {
      // ?:
      if (
         preg_match('/^[\x20-\x7E]*$/D', $value) === 1
         && ($value === '' || ($value[0] !== ' ' && $value[strlen($value) - 1] !== ' '))
         && preg_match('/^=\?base64\?.*\?=$/Dis', $value) !== 1
      ) {
         return $value;
      }

      // :
      return '=?base64?' . base64_encode($value) . '?=';
   }

   /**
    * The `x-mcp-header` annotations of a tool's input schema — header name →
    * the argument's path — or null when one is invalid: empty or not a token,
    * repeated (case-insensitively), on anything but a `string`, `integer` or
    * `boolean`, or reached through anything but a chain of `properties`.
    *
    * @return null|array<string,array<int,string>>
    */
   private static function annotate (mixed $schema): null|array
   {
      // ?: No schema, no annotation
      if (is_array($schema) === false) {
         return [];
      }

      // !
      $headers = [];
      $names = [];

      // ? Every annotation reached through `properties`, each valid…
      if (self::chain($schema, [], $headers, $names, 0) === false) {
         return null;
      }
      // ? …and no other annotation anywhere (`items`, `oneOf`, `$ref`, the root…)
      if (self::tally($schema, 0) !== count($headers)) {
         return null;
      }

      // :
      return $headers;
   }

   /**
    * Collect the annotations reached through `properties`.
    *
    * @param array<mixed> $schema
    * @param array<int,string> $path
    * @param array<string,array<int,string>> $headers
    * @param array<string,true> $names
    */
   private static function chain (array $schema, array $path, array &$headers, array &$names, int $depth): bool
   {
      // ? Fail closed past a sane depth
      if ($depth > 64) {
         return false;
      }
      // !
      $properties = $schema['properties'] ?? null;
      // ?
      if (is_array($properties) === false) {
         return true;
      }

      // @@
      foreach ($properties as $key => $property) {
         if (is_array($property) === false) {
            continue;
         }
         $here = [...$path, (string) $key];

         if (array_key_exists('x-mcp-header', $property)) {
            $name = $property['x-mcp-header'];
            if (is_string($name) === false || preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', $name) !== 1) {
               return false;
            }
            $folded = strtolower($name);
            if (isset($names[$folded])) {
               return false;
            }
            if (in_array($property['type'] ?? null, ['string', 'integer', 'boolean'], true) === false) {
               return false;
            }
            $names[$folded] = true;
            $headers[$name] = $here;
         }

         if (self::chain($property, $here, $headers, $names, $depth + 1) === false) {
            return false;
         }
      }

      // :
      return true;
   }

   /**
    * How many `x-mcp-header` annotations a schema holds, at any depth (past
    * the bound: more than any chain can reach) — counted only where a key is
    * a keyword: never a name in a map of schemas (`properties`, `$defs`…),
    * never inside a value keyword (`default`, `enum`, `const`, `examples`) or a
    * list of names (`required`, `dependentRequired`).
    */
   private static function tally (mixed $schema, int $depth): int
   {
      // ?
      if (is_array($schema) === false) {
         return 0;
      }
      if ($depth > 64) {
         return PHP_INT_MAX;
      }

      // @@ A list of schemas (`oneOf`, `prefixItems`…), or one schema node
      $count = 0;
      $Nodes = [];
      if (array_is_list($schema)) {
         $Nodes = $schema;
      }
      else {
         foreach ($schema as $key => $value) {
            if ($key === 'x-mcp-header') {
               $count++;

               continue;
            }
            if (in_array($key, ['default', 'enum', 'const', 'examples', 'required', 'dependentRequired'], true)) {
               continue;
            }
            if (
               in_array($key, ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas', 'dependencies'], true)
               && is_array($value)
            ) {
               foreach ($value as $Node) {
                  $Nodes[] = $Node;
               }

               continue;
            }
            $Nodes[] = $value;
         }
      }
      foreach ($Nodes as $Node) {
         $inner = self::tally($Node, $depth + 1);
         if ($inner === PHP_INT_MAX) {
            return PHP_INT_MAX;
         }
         $count += $inner;
      }

      // :
      return $count;
   }

   /**
    * The raw JSON text of `result.requestState` in an answer, exactly as it
    * arrived; null when there is none.
    */
   private static function extract (string $message): null|string
   {
      // !
      $result = self::locate($message, 0, 'result');
      if ($result === null || $message[$result[0]] !== '{') {
         return null;
      }
      $state = self::locate($message, $result[0], 'requestState');

      // :
      return $state === null ? null : substr($message, $state[0], $state[1] - $state[0]);
   }

   /**
    * The span (`[start, end)`) of a member's value in the JSON object starting
    * at `$offset`; null when the object has no such member.
    *
    * @return null|array{0:int,1:int}
    */
   private static function locate (string $JSON, int $offset, string $key): null|array
   {
      // !
      $index = self::skip($JSON, $offset, true);
      // ?
      if (($JSON[$index] ?? '') !== '{') {
         return null;
      }
      $index++;

      // @@
      while (true) {
         $index = self::skip($JSON, $index, true);
         $char = $JSON[$index] ?? '';
         if ($char === '}' || $char !== '"') {
            return null;
         }
         $end = self::skip($JSON, $index, false);
         $name = json_decode(substr($JSON, $index, $end - $index));
         $index = self::skip($JSON, $end, true);
         if (($JSON[$index] ?? '') !== ':') {
            return null;
         }
         $start = self::skip($JSON, $index + 1, true);
         $end = self::skip($JSON, $start, false);
         if ($name === $key) {
            return [$start, $end];
         }
         $index = self::skip($JSON, $end, true);
         if (($JSON[$index] ?? '') !== ',') {
            return null;
         }
         $index++;
      }
   }

   /**
    * Skip whitespace (`$blank`) or one whole JSON value from `$index`; the
    * index after it.
    */
   private static function skip (string $JSON, int $index, bool $blank): int
   {
      // !
      $length = strlen($JSON);

      // ?: Whitespace
      if ($blank) {
         while ($index < $length && ($JSON[$index] === ' ' || $JSON[$index] === "\t" || $JSON[$index] === "\n" || $JSON[$index] === "\r")) {
            $index++;
         }

         return $index;
      }

      // @@ A value: strings, nested brackets, then a scalar run
      $depth = 0;
      $string = false;
      while ($index < $length) {
         $char = $JSON[$index];
         if ($string) {
            if ($char === '\\') {
               $index += 2;

               continue;
            }
            if ($char === '"') {
               $string = false;
               if ($depth === 0) {
                  return $index + 1;
               }
            }
         }
         else if ($char === '"') {
            $string = true;
         }
         else if ($char === '{' || $char === '[') {
            $depth++;
         }
         else if ($char === '}' || $char === ']') {
            if ($depth === 0) {
               return $index;
            }
            $depth--;
            if ($depth === 0) {
               return $index + 1;
            }
         }
         else if ($depth === 0 && ($char === ',' || $char === ' ' || $char === "\t" || $char === "\n" || $char === "\r")) {
            return $index;
         }
         $index++;
      }

      // :
      return $index;
   }

   /**
    * Send one request in the agreed era and return its result — opening the
    * era first, re-probing or re-opening once when the server lost it,
    * refreshing the tools once on a header mismatch, resending
    * `input_required` with its state.
    *
    * @param array<string,mixed> $params
    *
    * @return array<string,mixed>
    *
    * @throws Rejection
    * @throws Failure
    */
   private function ask (string $method, array $params): array
   {
      // !
      $reprobed = false;
      $reopened = false;
      $refreshed = false;
      $resends = 0;
      $state = null;

      // @@
      while (true) {
         $this->open();

         $id = ++$this->id;
         $Exchange = $this->compose($method, $params, $id, (string) $this->revision, $state);
         $Reply = $this->deliver($Exchange);
         $this->size = strlen($Reply->message ?? '');

         // ? The HTTP status the era rules read
         if ($this->Transport->HTTP) {
            $status = (int) $Reply->status;
            if ($status === 401 || $status === 403) {
               throw $this->refuse($Reply);
            }
            // ? A lost legacy session: one new `initialize`, one resend
            if ($status === 404 && $this->stateless === false && $this->session !== null && $reopened === false) {
               $reopened = true;
               $this->session = null;
               $this->opened = false;

               continue;
            }
            // ? A stateless era the server no longer speaks: one new probe
            if ($status === 400 && $this->stateless && $reprobed === false && self::modern($Reply->message) === false) {
               $reprobed = true;
               $this->forget();

               continue;
            }
            // ? A server failure, a timeout or a rate limit is `Transport`
            //   (trying again may help), even with a JSON-RPC error in its
            //   body — kept as the previous
            if ($status >= 500 || $status === 408 || $status === 429) {
               $Previous = null;
               try {
                  $error = $this->decode($Reply, $id)['error'] ?? null;
                  if (is_array($error)) {
                     /** @var array{code:int,message:string,data?:mixed} $error */
                     $Previous = new Rejection($error['code'], $error['message'], $error['data'] ?? null);
                  }
               }
               catch (Failure) {
                  // (no JSON-RPC answer in the body: nothing to keep)
               }

               throw new Failure(
                  Kinds::Transport,
                  "MCP client: the server answered HTTP {$status}.",
                  $status,
                  null,
                  $Previous,
                  $Reply->retryAfter
               );
            }
         }

         $answer = $this->decode($Reply, $id);

         // ? An error
         if (isset($answer['error'])) {
            /** @var array{code:int,message:string,data?:mixed} $error */
            $error = $answer['error'];
            if ($error['code'] === MCP::UNSUPPORTED_VERSION && $this->stateless && $reprobed === false) {
               $reprobed = true;
               $this->forget();

               continue;
            }
            if (
               $error['code'] === MCP::HEADER_MISMATCH
               && $method === 'tools/call'
               && $this->Transport->HTTP
               && $this->stateless
               && $refreshed === false
            ) {
               $refreshed = true;
               $this->walk();

               continue;
            }

            throw new Rejection($error['code'], $error['message'], $error['data'] ?? null);
         }
         // ? A success outside `200`
         if ($this->Transport->HTTP && $Reply->status !== 200) {
            throw self::fail($Reply);
         }

         /** @var array<string,mixed> $result */
         $result = $answer['result'];
         $type = $result['resultType'] ?? 'complete';

         // ?: Complete
         if ($type === 'complete') {
            return $result;
         }
         // ? More input wanted: only its state can be given back
         if ($type === 'input_required') {
            if (array_key_exists('inputRequests', $result)) {
               throw new Failure(Kinds::Protocol, "MCP client: the {$method} answer asks for input this client did not declare (inputRequests).");
            }
            $state = is_string($result['requestState'] ?? null) ? self::extract((string) $Reply->message) : null;
            if ($state === null) {
               throw new Failure(Kinds::Protocol, "MCP client: the {$method} answer is input_required without a requestState.");
            }
            if (++$resends > self::RESENDS) {
               throw new Failure(Kinds::Protocol, "MCP client: the {$method} answer is still input_required after " . self::RESENDS . ' resends.');
            }

            continue;
         }

         throw new Failure(Kinds::Protocol, "MCP client: the {$method} answer has an invalid resultType.");
      }
   }

   /**
    * Make sure the era is known and, in the legacy era, the session open.
    *
    * @throws Rejection
    * @throws Failure
    */
   private function open (): void
   {
      // ! A peer that ended while idle is released (its generation changes)
      $this->Transport->prepare();

      // ? A known era
      if ($this->revision !== null) {
         if ($this->stateless || ($this->opened && $this->generation === $this->Transport->generation)) {
            return;
         }

         $this->initialize($this->revision);

         return;
      }

      // ? A verdict cached for this peer
      $cached = $this->Transport->peer === '' ? null : (self::$eras[$this->Transport->peer] ?? null);
      if ($cached !== null) {
         if (in_array($cached, MCP::STATELESS, true)) {
            $this->revision = $cached;

            return;
         }

         // ? A stale legacy verdict (the peer moved to the stateless era):
         //   refused, or answered with a 4xx other than 401/403/408/429 (a
         //   timeout or a rate limit is no verdict) or a revision this client
         //   does not speak — forgotten, probed once
         try {
            $this->initialize($cached);

            return;
         }
         catch (Rejection) {
            $this->forget();
         }
         catch (Failure $Failure) {
            $stale = $Failure->kind === Kinds::Version
               || ($Failure->status >= 400 && $Failure->status < 500 && in_array($Failure->status, [401, 403, 408, 429], true) === false);
            if ($stale === false) {
               throw $Failure;
            }
            $this->forget();
         }
      }

      // @
      $this->probe();
   }

   /**
    * Find the server's era: `server/discover` in the stateless revision, read
    * by the transport's rules — then stateless, `initialize`, or a failure.
    *
    * @throws Rejection
    * @throws Failure
    */
   private function probe (): void
   {
      // !
      $revision = MCP::STATELESS[0];
      $id = ++$this->id;
      $HTTP = $this->Transport->HTTP;
      $deadline = $HTTP ? null : (int) hrtime(true) + self::PROBE * 1_000_000_000;
      $Exchange = $this->compose('server/discover', [], $id, $revision, null, $deadline);

      // @
      try {
         $Reply = $this->Transport->send($Exchange);
      }
      catch (Failure $Failure) {
         // ? stdio: an error, silence or the process exiting all mean legacy.
         //   HTTP: an answer that is not the probe's means legacy; no answer is a failure
         if ($HTTP === false || $Failure->kind === Kinds::Protocol) {
            $this->initialize(MCP::VERSIONS[0]);

            return;
         }

         throw $Failure;
      }

      // !
      $answer = self::read($Reply->message);
      $result = $answer['result'] ?? null;
      $error = $answer['error'] ?? null;
      $code = is_array($error) && is_int($error['code'] ?? null) ? $error['code'] : null;
      $supported = is_array($error) && is_array($error['data'] ?? null) ? ($error['data']['supported'] ?? null) : null;

      // ? HTTP: the status first
      if ($HTTP) {
         $status = (int) $Reply->status;
         if ($status === 401 || $status === 403) {
            throw $this->refuse($Reply);
         }
         // ? No verdict: a redirect, a server failure, a timeout, a rate limit
         //   or a refused request shape — nothing is remembered
         if (($status >= 300 && $status < 400) || $status >= 500 || in_array($status, [406, 408, 413, 415, 429], true) || $status < 200) {
            throw self::fail($Reply);
         }
         // ? A modern refusal of the probe's headers or capabilities: stateless
         if ($status === 400 && ($code === MCP::HEADER_MISMATCH || $code === MCP::MISSING_CAPABILITY)) {
            $this->remember($revision);

            return;
         }
         // ? A modern version refusal: choose a revision both speak
         if ($status === 400 && $code === MCP::UNSUPPORTED_VERSION && is_array($supported)) {
            $this->choose($supported, null);

            return;
         }
         // ? A discovery
         if ($status === 200 && is_array($result) && self::discover($result)) {
            /** @var array{supportedVersions:array<mixed>,capabilities?:mixed} $result */
            $this->choose($result['supportedVersions'], $result['capabilities'] ?? null);

            return;
         }

         // @ Anything else: legacy
         $this->initialize(MCP::VERSIONS[0]);

         return;
      }

      // ? stdio: a discovery
      if (is_array($result) && self::discover($result)) {
         /** @var array{supportedVersions:array<mixed>,capabilities?:mixed} $result */
         $this->choose($result['supportedVersions'], $result['capabilities'] ?? null);

         return;
      }
      // ? A modern version refusal
      if ($code === MCP::UNSUPPORTED_VERSION) {
         $this->choose(is_array($supported) ? $supported : [], null);

         return;
      }

      // @ Any other answer: legacy
      $this->initialize(MCP::VERSIONS[0]);
   }

   /**
    * Pick the revision to speak from the server's list: a stateless one both
    * speak, else a legacy one (through `initialize`).
    *
    * @param array<mixed> $supported
    *
    * @throws Rejection
    * @throws Failure `Version` when none is shared; `Protocol` when the server offers no tools.
    */
   private function choose (array $supported, mixed $capabilities): void
   {
      // @@ Stateless first
      foreach (MCP::STATELESS as $revision) {
         if (in_array($revision, $supported, true)) {
            if ($capabilities !== null && (is_array($capabilities) === false || isset($capabilities['tools']) === false)) {
               throw new Failure(Kinds::Protocol, 'MCP client: the server offers no tools.');
            }
            $this->remember($revision);

            return;
         }
      }
      // @@ Then a session revision
      foreach (MCP::VERSIONS as $revision) {
         if (in_array($revision, $supported, true)) {
            $this->initialize($revision);

            return;
         }
      }

      // :
      $theirs = [];
      foreach ($supported as $revision) {
         $theirs[] = is_string($revision) ? $revision : '?';
      }
      throw new Failure(Kinds::Version, 'MCP client: no protocol revision in common — the server speaks ['
         . implode(', ', $theirs) . '], this client [' . implode(', ', [...MCP::STATELESS, ...MCP::VERSIONS]) . '].');
   }

   /**
    * Open a legacy session: `initialize`, its answer checked, then
    * `notifications/initialized`. Never cancelled.
    *
    * @throws Rejection
    * @throws Failure
    */
   private function initialize (string $revision): void
   {
      // !
      $this->session = null;
      $this->opened = false;
      $id = ++$this->id;
      $Exchange = $this->compose('initialize', [
         'protocolVersion' => $revision,
         'capabilities' => new stdClass,
         'clientInfo' => ['name' => $this->name, 'version' => $this->version]
      ], $id, $revision, null);

      // @
      $Reply = $this->Transport->send($Exchange);
      if ($this->Transport->HTTP) {
         $status = (int) $Reply->status;
         if ($status === 401 || $status === 403) {
            throw $this->refuse($Reply);
         }
         // ? A server failure, a timeout or a rate limit, whatever its body says
         if ($status >= 500 || $status === 408 || $status === 429) {
            throw self::fail($Reply);
         }
      }
      $answer = $this->decode($Reply, $id);
      if (isset($answer['error'])) {
         /** @var array{code:int,message:string,data?:mixed} $error */
         $error = $answer['error'];

         throw new Rejection($error['code'], $error['message'], $error['data'] ?? null);
      }
      if ($this->Transport->HTTP && $Reply->status !== 200) {
         throw self::fail($Reply);
      }

      /** @var array<string,mixed> $result */
      $result = $answer['result'];
      $agreed = $result['protocolVersion'] ?? null;
      $capabilities = $result['capabilities'] ?? null;

      // ? A revision this client does not speak: the session it opened ends
      //   under the revision asked for
      if (is_string($agreed) === false || in_array($agreed, MCP::VERSIONS, true) === false) {
         $this->abandon($Reply->session, $revision);
         $this->drop();

         $named = is_string($agreed) ? $agreed : '?';
         throw new Failure(Kinds::Version, "MCP client: the server agreed to the revision {$named} — this client speaks ["
            . implode(', ', MCP::VERSIONS) . '].');
      }
      // ? No tools offered: no tools request is ever sent
      if (is_array($capabilities) === false || isset($capabilities['tools']) === false) {
         $this->abandon($Reply->session, $agreed);
         $this->drop();

         throw new Failure(Kinds::Protocol, 'MCP client: the server offers no tools.');
      }
      // ? The session id: visible ASCII, bounded
      $session = $Reply->session;
      if ($session !== null && preg_match(self::SESSION, $session) !== 1) {
         $this->drop();

         throw new Failure(Kinds::Protocol, 'MCP client: the server sent an invalid Mcp-Session-Id.');
      }

      $this->session = $session;
      $this->revision = $agreed;

      // @ The session opens
      $Initialized = $this->compose('notifications/initialized', [], null, $agreed, null);
      $Reply = $this->Transport->send($Initialized);
      if ($this->Transport->HTTP) {
         $status = (int) $Reply->status;
         if ($status === 401 || $status === 403) {
            throw $this->refuse($Reply);
         }
         if ($status !== 202 && $status !== 200) {
            throw self::fail($Reply);
         }
      }

      $this->opened = true;
      $this->generation = $this->Transport->generation;
      $this->remember($agreed);
   }

   /**
    * Compose one message and its headers in a revision's era.
    *
    * @param array<string,mixed> $params
    * @param null|string $state The raw `requestState` to echo.
    */
   private function compose (
      string $method,
      array $params,
      null|int $id,
      string $revision,
      null|string $state,
      null|int $deadline = null
   ): Exchange
   {
      // !
      $stateless = in_array($revision, MCP::STATELESS, true);
      $placeholder = null;
      if ($state !== null) {
         $placeholder = '__bootgly_request_state_' . bin2hex(random_bytes(8)) . '__';
         $params['requestState'] = $placeholder;
      }
      if ($stateless) {
         $params['_meta'] = [
            self::REVISION => $revision,
            self::CAPABILITIES => new stdClass,
            self::INFO => ['name' => $this->name, 'version' => $this->version]
         ];
      }
      $message = ['jsonrpc' => '2.0'];
      if ($id !== null) {
         $message['id'] = $id;
      }
      $message['method'] = $method;
      $message['params'] = $params === [] ? new stdClass : $params;

      // @ Encode; the state goes back exactly as it arrived
      $encoded = json_encode($message, self::ENCODING);
      if ($placeholder !== null) {
         $encoded = str_replace("\"{$placeholder}\"", $state, $encoded);
      }

      // ! The headers (HTTP)
      $headers = [];
      if ($this->Transport->HTTP && $method !== 'initialize') {
         $headers['MCP-Protocol-Version'] = $revision;
         if ($stateless) {
            $headers['Mcp-Method'] = $method;
            if ($method === 'tools/call' && is_string($params['name'] ?? null)) {
               $headers['Mcp-Name'] = self::encode($params['name']);
               $headers += $this->mirror($params['name'], $params['arguments'] ?? []);
            }
         }
      }

      // :
      return new Exchange(
         message: $encoded,
         id: $id,
         revision: $revision,
         session: $stateless ? null : $this->session,
         headers: $headers,
         deadline: $deadline
      );
   }

   /**
    * The `Mcp-Param-*` headers of a call: each annotated argument's value,
    * read at its path (omitted when absent or null).
    *
    * @return array<string,string>
    *
    * @throws InvalidArgumentException An annotated value that cannot be a header.
    */
   private function mirror (string $tool, mixed $arguments): array
   {
      // !
      $headers = [];

      // @@
      foreach ($this->annotations[$tool] ?? [] as $header => $path) {
         $value = $arguments;
         foreach ($path as $segment) {
            $value = is_array($value) && array_key_exists($segment, $value) ? $value[$segment] : null;
         }

         if ($value === null) {
            continue;
         }
         if (is_string($value)) {
            $headers["Mcp-Param-{$header}"] = self::encode($value);
         }
         else if (is_bool($value)) {
            $headers["Mcp-Param-{$header}"] = $value ? 'true' : 'false';
         }
         else if (is_int($value) && abs($value) <= 9_007_199_254_740_991) {
            $headers["Mcp-Param-{$header}"] = (string) $value;
         }
         else {
            throw new InvalidArgumentException("MCP client: the argument of the header '{$header}' must be a string, an integer in the safe range or a boolean.");
         }
      }

      // :
      return $headers;
   }

   /**
    * Send an exchange; past its deadline, cancel it where the era wants a
    * notification for that (stdio; legacy HTTP), then fail.
    *
    * @throws Failure
    */
   private function deliver (Exchange $Exchange): Reply
   {
      // @
      try {
         return $this->Transport->send($Exchange);
      }
      catch (Failure $Failure) {
         if ($Failure->kind === Kinds::Timeout && $Exchange->id !== null) {
            $this->cancel($Exchange->id, $Exchange->revision);
         }

         throw $Failure;
      }
   }

   /**
    * Tell the server a request is cancelled, best effort and within
    * `MCP_Client::CANCEL` seconds — on HTTP in the stateless era the closed
    * answer already was the cancellation.
    */
   private function cancel (int $id, string $revision): void
   {
      // ?
      if ($this->Transport->HTTP && in_array($revision, MCP::STATELESS, true)) {
         return;
      }

      // @
      try {
         $this->Transport->send($this->compose(
            'notifications/cancelled',
            ['requestId' => $id, 'reason' => 'timeout'],
            null,
            $revision,
            null,
            hrtime(true) + self::CANCEL * 1_000_000_000
         ));
      }
      catch (Throwable) {
         // ! Best effort: the request already failed
      }
   }

   /**
    * The answer to request `$id`, checked: a JSON-RPC response object with an
    * error (code and message) or, carrying the id, a result object.
    *
    * @return array<string,mixed>
    *
    * @throws Failure `Protocol` for anything else.
    */
   private function decode (Reply $Reply, int $id): array
   {
      // !
      $answer = self::read($Reply->message);

      // ?
      if ($answer === null) {
         throw $Reply->status !== null && $Reply->status !== 200
            ? self::fail($Reply)
            : new Failure(Kinds::Protocol, 'MCP client: the server sent no JSON-RPC answer.', (int) $Reply->status);
      }
      // ? An error: for this request (or a refusal that names none)
      if (array_key_exists('error', $answer)) {
         $error = $answer['error'];
         $named = $answer['id'] ?? null;
         if (
            is_array($error) === false
            || is_int($error['code'] ?? null) === false
            || is_string($error['message'] ?? null) === false
            || ($named !== null && $named !== $id)
         ) {
            throw new Failure(Kinds::Protocol, 'MCP client: the server sent a malformed JSON-RPC error.', (int) $Reply->status);
         }

         return $answer;
      }
      // ? A result: for this request, an object
      $result = $answer['result'] ?? null;
      if (
         ($answer['id'] ?? null) !== $id
         || is_array($result) === false
         || ($result !== [] && array_is_list($result))
      ) {
         throw new Failure(Kinds::Protocol, 'MCP client: the server sent no result object for the request.', (int) $Reply->status);
      }

      // :
      return $answer;
   }

   /**
    * Decode an answer: a JSON-RPC 2.0 response object, or null.
    *
    * @return null|array<string,mixed>
    */
   private static function read (null|string $message): null|array
   {
      // ?
      if ($message === null || $message === '') {
         return null;
      }

      // !
      try {
         $answer = Transport::decode($message);
      }
      catch (JsonException) {
         return null;
      }

      // ?:
      if (
         is_array($answer) === false
         || ($answer['jsonrpc'] ?? null) !== '2.0'
         || (array_key_exists('result', $answer) === false && array_key_exists('error', $answer) === false)
      ) {
         return null;
      }

      // :
      /** @var array<string,mixed> $answer */
      return $answer;
   }

   /**
    * Whether a result is a `DiscoverResult` (a list of supported revisions).
    *
    * @param array<mixed> $result
    */
   private static function discover (array $result): bool
   {
      // !
      $supported = $result['supportedVersions'] ?? null;

      // :
      return is_array($supported) && array_is_list($supported);
   }

   /**
    * Whether an HTTP error body is a modern refusal: `-32020`, `-32021` or
    * `-32022`.
    */
   private static function modern (null|string $message): bool
   {
      // !
      $answer = self::read($message);
      $code = is_array($answer['error'] ?? null) ? ($answer['error']['code'] ?? null) : null;

      // :
      return in_array($code, [MCP::HEADER_MISMATCH, MCP::MISSING_CAPABILITY, MCP::UNSUPPORTED_VERSION], true);
   }

   /**
    * The failure for an HTTP answer the client cannot use: `Transport` for a
    * `5xx` (or none), a `408` or a `429` (trying again may help), `Protocol`
    * for any other status.
    */
   private static function fail (Reply $Reply): Failure
   {
      // !
      $status = (int) $Reply->status;

      // :
      return new Failure(
         $status >= 500 || $status === 0 || $status === 408 || $status === 429 ? Kinds::Transport : Kinds::Protocol,
         "MCP client: the server answered HTTP {$status}.",
         $status,
         retryAfter: $Reply->retryAfter
      );
   }

   /**
    * The failure for refused credentials (`401`/`403`), with the challenge.
    */
   private function refuse (Reply $Reply): Failure
   {
      // :
      return new Failure(
         Kinds::Authentication,
         "MCP client: the server refused the credentials (HTTP {$Reply->status}).",
         (int) $Reply->status,
         $Reply->challenge,
         retryAfter: $Reply->retryAfter
      );
   }

   /**
    * Settle the era on a revision and cache it for the peer (bounded).
    */
   private function remember (string $revision): void
   {
      // !
      $this->revision = $revision;
      $peer = $this->Transport->peer;

      // ?
      if ($peer === '') {
         return;
      }

      // @
      unset(self::$eras[$peer]);
      if (count(self::$eras) >= self::ERAS) {
         unset(self::$eras[array_key_first(self::$eras)]);
      }
      self::$eras[$peer] = $revision;
   }

   /**
    * Forget the era (here and in the cache): the next request probes again.
    */
   private function forget (): void
   {
      // @
      if ($this->Transport->peer !== '') {
         unset(self::$eras[$this->Transport->peer]);
      }
      $this->revision = null;
      $this->session = null;
      $this->opened = false;
   }

   /**
    * End a session the server opened in an `initialize` answer the client
    * refuses (best effort): the transport sends its `DELETE`. An id that is
    * not a valid `Mcp-Session-Id` is never sent.
    */
   private function abandon (#[SensitiveParameter] null|string $session, string $revision): void
   {
      // ?
      if ($session === null || preg_match(self::SESSION, $session) !== 1) {
         return;
      }

      // @
      try {
         $this->Transport->end($session, $revision);
      }
      catch (Throwable) {
         // ! Best effort: the refusal is what the caller sees
      }
   }

   /**
    * Close a session the client refuses (best effort) and forget it.
    */
   private function drop (): void
   {
      // @
      try {
         $this->Transport->close();
      }
      catch (Throwable) {
         // ! Best effort: the refusal is what the caller sees
      }
      $this->session = null;
      $this->opened = false;
   }

   /**
    * Hand a failure to the Reporter, when there is one; what it throws is dropped.
    */
   private function report (Failure $Failure): void
   {
      // ?
      if ($this->Reporter === null) {
         return;
      }

      // @
      try {
         ($this->Reporter)($Failure);
      }
      catch (Throwable) {
         // ! Dropped
      }
   }
}
