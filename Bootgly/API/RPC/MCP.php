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
use function array_is_list;
use function array_key_exists;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_object;
use function is_string;
use function json_decode;
use function json_encode;
use function str_contains;
use Closure;
use InvalidArgumentException;
use JsonException;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionUnionType;
use RuntimeException;
use stdClass;
use Throwable;
use UnexpectedValueException;

use Bootgly\API\RPC\JSON\Fault;


/**
 * Model Context Protocol server core, transport-independent, over `RPC\JSON`:
 * `initialize` (revision negotiation, capabilities, server info),
 * `notifications/initialized`, `ping`, tools and — when the application gives
 * them — resources and prompts. Sessions, authentication and the transport
 * (Streamable HTTP, stdio) stay outside: the server keeps no per-client state.
 * Whatever belongs to one call — the client's session, its identity — travels
 * as that call's `$context` (`handle($payload, $context)`) and reaches every
 * application closure as its last argument, so one instance may serve every
 * client of a worker, Fibers included.
 *
 * The application's closures (`$context` last in each):
 *
 * - `Lister`: `fn (mixed $context): array` — the tools, each
 *   `['name' => …, 'description' => …, 'inputSchema' => …]`;
 * - `Caller`: `fn (string $name, array $arguments, mixed $context): mixed` —
 *   the tool result (`['content' => […], 'isError' => bool]`); a tool failure
 *   is a result with `isError: true`, never a protocol error;
 * - `Resources`: `fn (mixed $context): array` — the resources (`uri`, `name`, …);
 * - `Templates`: `fn (mixed $context): array` — the resource templates;
 * - `Reader`: `fn (string $URI, mixed $context): array` — the contents of a
 *   resource; raise `JSON\Fault(MCP::RESOURCE_NOT_FOUND, …)` for an unknown URI;
 * - `Prompts`: `fn (mixed $context): array` — the prompts (`name`, `arguments`, …);
 * - `Prompter`: `fn (string $name, array $arguments, mixed $context): mixed` —
 *   the `prompts/get` result (`['description' => …, 'messages' => […]]`);
 *   raise `JSON\Fault(JSON::INVALID_PARAMS, …)` for an unknown prompt;
 * - `Initializer`: `fn (string $revision, array $params, mixed $context): void`
 *   — told the revision agreed at `initialize`, so the transport stores it in
 *   that call's session.
 *
 * A method result of `[]` or `null` is sent as `{}`; any other value is sent
 * as it is. `initialize` inside a batch is refused: the whole batch answers
 * Invalid Request.
 *
 * Two eras. The session revisions (`MCP::VERSIONS`) open with `initialize`;
 * the stateless revision (`MCP::STATELESS`, opt-in through `stateless: true`)
 * has no `initialize`: every request carries its revision and the client's
 * capabilities in `params._meta`, and `server/discover` describes the server.
 * With the switch on, each request picks its era: `initialize` is always a
 * session request; a request whose `params._meta` carries
 * `io.modelcontextprotocol/protocolVersion` is stateless; anything else is a
 * session request, answered as before. On a stateless request:
 *
 * - the `Initializer` is never called — a closure must not depend on what it
 *   stored;
 * - a closure that declares exactly one parameter after its signature above
 *   (untyped, or typed to take an array: `array`, `mixed`, `null|array`…)
 *   receives the request's `_meta` there; variadic closures and first-class
 *   callables of internal functions never do, and session requests never
 *   pass it;
 * - every result gets `resultType: "complete"` unless it carries one
 *   (`complete` or `input_required`), its `_meta` gets the server's
 *   `io.modelcontextprotocol/serverInfo` unless the application set it, and
 *   `server/discover`, the lists and `resources/read` carry the cache hints
 *   (`ttlMs`, `cacheScope`); a list or scalar result is an internal error;
 * - `JSON\Fault(MCP::RESOURCE_NOT_FOUND, …)` is answered `-32602`;
 * - a tool whose `inputSchema` uses `x-mcp-header` is not supported: it is
 *   left out of `tools/list` (reported) and called as an unknown tool;
 * - `ping`, `notifications/initialized`, `resources/subscribe`,
 *   `logging/setLevel`… answer Method not found;
 * - a batch carrying one is refused whole.
 */
final class MCP
{
   /**
    * Protocol revisions this server speaks, newest first. A client asking for
    * one of them gets it; any other request gets the newest.
    *
    * @var array<int,string>
    */
   public const array VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
   /**
    * Stateless protocol revisions this server speaks when `stateless` is on,
    * newest first — what `server/discover` lists as `supportedVersions`.
    *
    * @var array<int,string>
    */
   public const array STATELESS = ['2026-07-28'];
   /**
    * MCP's error code for an unknown resource URI (session revisions; a
    * stateless request gets `-32602` instead).
    */
   public const int RESOURCE_NOT_FOUND = -32002;
   /** MCP's error code for an HTTP header that disagrees with the request body. */
   public const int HEADER_MISMATCH = -32020;
   /** MCP's error code for a request needing a client capability it did not declare. */
   public const int MISSING_CAPABILITY = -32021;
   /** MCP's error code for a stateless revision this server does not speak. */
   public const int UNSUPPORTED_VERSION = -32022;

   /** The request `_meta` key naming a stateless request's revision. */
   private const string REVISION = 'io.modelcontextprotocol/protocolVersion';
   /** The request `_meta` key carrying the client's capabilities. */
   private const string CAPABILITIES = 'io.modelcontextprotocol/clientCapabilities';
   /** The result `_meta` key identifying the server. */
   private const string SERVER = 'io.modelcontextprotocol/serverInfo';
   /**
    * The methods a stateless request may name.
    *
    * @var array<string,true>
    */
   private const array METHODS = [
      'server/discover' => true,
      'tools/list' => true,
      'tools/call' => true,
      'resources/list' => true,
      'resources/templates/list' => true,
      'resources/read' => true,
      'prompts/list' => true,
      'prompts/get' => true,
      'notifications/cancelled' => true
   ];
   /**
    * The stateless results that carry the cache hints.
    *
    * @var array<string,true>
    */
   private const array CACHEABLE = [
      'server/discover' => true,
      'tools/list' => true,
      'resources/list' => true,
      'resources/templates/list' => true,
      'resources/read' => true,
      'prompts/list' => true
   ];

   // * Config
   /** The server name sent at `initialize` (`serverInfo.name`). */
   public private(set) string $name;
   /** The server version sent at `initialize` (`serverInfo.version`). */
   public private(set) string $version;
   /** Shown to the client's model at `initialize`: how to use these tools. */
   public private(set) null|string $instructions;
   /**
    * Whether the stateless revisions (`MCP::STATELESS`) are served beside the
    * session ones. Off, every request is answered as a session request and
    * `server/discover` is an unknown method.
    */
   public private(set) bool $stateless;
   /**
    * How long, in milliseconds, a client may cache a stateless cacheable
    * result (`ttlMs`): `server/discover`, the lists and `resources/read`.
    */
   public private(set) int $TTL;
   /**
    * Who may share a cached stateless result (`cacheScope`): `private` (this
    * client) or `public` — shared across authorization contexts, so only for
    * results that are the same for every caller.
    */
   public private(set) string $scope;

   // * Data
   private Closure $Caller;
   private null|Closure $Resources;
   private null|Closure $Reader;
   private null|Closure $Prompts;
   private null|Closure $Prompter;
   private null|Closure $Initializer;
   private null|Closure $Reporter;

   // * Metadata
   /**
    * The JSON-RPC dispatcher the protocol methods are registered on — for
    * introspection (its `batch` limit). Answer payloads through
    * `MCP::handle()`: it refuses what MCP forbids (`initialize` in a batch)
    * before they reach the dispatcher.
    */
   public private(set) JSON $JSON;


   /**
    * @param string $name The server name (`serverInfo.name`).
    * @param string $version The server version (`serverInfo.version`).
    * @param Closure $Lister `fn (mixed $context): array` — the tools.
    * @param Closure $Caller `fn (string $name, array $arguments, mixed $context): mixed` — call a tool.
    * @param null|string $instructions How the client's model should use the server.
    * @param null|Closure $Resources `fn (mixed $context): array` — the resources (with `Reader`).
    * @param null|Closure $Templates `fn (mixed $context): array` — the resource templates.
    * @param null|Closure $Reader `fn (string $URI, mixed $context): array` — read a resource (with `Resources`).
    * @param null|Closure $Prompts `fn (mixed $context): array` — the prompts (with `Prompter`).
    * @param null|Closure $Prompter `fn (string $name, array $arguments, mixed $context): mixed` — get a prompt.
    * @param null|Closure $Initializer `fn (string $revision, array $params, mixed $context): void` — told the agreed revision.
    * @param null|Closure $Reporter Internal failures, as `JSON` takes them.
    * @param int $batch The most requests one batch may carry, as `JSON` takes it.
    * @param bool $stateless Serve the stateless revisions (`MCP::STATELESS`) too.
    * @param int $TTL `ttlMs` of the stateless cacheable results, in milliseconds.
    * @param string $scope `cacheScope` of the stateless cacheable results: `private` or `public`.
    *
    * @throws InvalidArgumentException A negative `$TTL`, a `$scope` other than `private` or `public`,
    *         or a negative `$batch`.
    */
   public function __construct (
      string $name,
      string $version,
      Closure $Lister,
      Closure $Caller,
      null|string $instructions = null,
      null|Closure $Resources = null,
      null|Closure $Templates = null,
      null|Closure $Reader = null,
      null|Closure $Prompts = null,
      null|Closure $Prompter = null,
      null|Closure $Initializer = null,
      null|Closure $Reporter = null,
      int $batch = 100,
      bool $stateless = false,
      int $TTL = 0,
      string $scope = 'private'
   )
   {
      // ?
      if ($TTL < 0) {
         throw new InvalidArgumentException("MCP: the cache TTL cannot be negative ({$TTL}).");
      }
      if ($scope !== 'private' && $scope !== 'public') {
         throw new InvalidArgumentException("MCP: the cache scope must be 'private' or 'public' ('{$scope}').");
      }

      // * Config
      $this->name = $name;
      $this->version = $version;
      $this->instructions = $instructions;
      $this->stateless = $stateless;
      $this->TTL = $TTL;
      $this->scope = $scope;

      // * Data
      $this->Caller = $Caller;
      $this->Resources = $Resources;
      $this->Reader = $Reader;
      $this->Prompts = $Prompts;
      $this->Prompter = $Prompter;
      $this->Initializer = $Initializer;
      $this->Reporter = $Reporter;

      // * Metadata
      // ! Which closures take a stateless request's `_meta` as one more argument
      $takes = [
         'Lister' => self::inspect($Lister, 1),
         'Caller' => self::inspect($Caller, 3),
         'Resources' => $Resources !== null && self::inspect($Resources, 1),
         'Templates' => $Templates !== null && self::inspect($Templates, 1),
         'Reader' => $Reader !== null && self::inspect($Reader, 2),
         'Prompts' => $Prompts !== null && self::inspect($Prompts, 1),
         'Prompter' => $Prompter !== null && self::inspect($Prompter, 3)
      ];
      // ! The methods: `fn (array $params, mixed $context, null|array $meta): mixed`
      //   (`$meta`: a stateless request's `_meta`, null on a session request)
      $Methods = [
         'initialize' => fn (array $params, mixed $context): array => $this->initialize($params, $context),
         'notifications/initialized' => static fn (): null => null,
         'notifications/cancelled' => static fn (): null => null,
         'ping' => static fn (): null => null,
         'tools/list' => fn (array $params, mixed $context, null|array $meta): array => [
            'tools' => $this->list($context, $meta, $Lister, $takes['Lister'])
         ],
         'tools/call' => fn (array $params, mixed $context, null|array $meta): mixed => $this->call(
            $params, $context, $meta, $Lister, $takes['Lister'], $takes['Caller']
         )
      ];
      if ($Resources !== null && $Reader !== null) {
         $Methods['resources/list'] = static fn (array $params, mixed $context, null|array $meta): array => [
            'resources' => self::invoke($Resources, $takes['Resources'], $meta, $context)
         ];
         $Methods['resources/templates/list'] = static fn (array $params, mixed $context, null|array $meta): array => [
            'resourceTemplates' => $Templates !== null ? self::invoke($Templates, $takes['Templates'], $meta, $context) : []
         ];
         $Methods['resources/read'] = fn (array $params, mixed $context, null|array $meta): array => $this->read(
            $params, $context, $meta, $Reader, $takes['Reader']
         );
      }
      if ($Prompts !== null && $Prompter !== null) {
         $Methods['prompts/list'] = static fn (array $params, mixed $context, null|array $meta): array => [
            'prompts' => self::invoke($Prompts, $takes['Prompts'], $meta, $context)
         ];
         $Methods['prompts/get'] = fn (array $params, mixed $context, null|array $meta): mixed => $this->prompt(
            $params, $context, $meta, $Prompter, $takes['Prompter']
         );
      }
      if ($stateless) {
         $Methods['server/discover'] = fn (array $params, mixed $context, null|array $meta): array => $this->discover($meta);
      }
      // ! Each request answered in its era; an empty result is an object on the wire
      foreach ($Methods as $method => $Method) {
         $Methods[$method] = fn (array $params, mixed $context): mixed => $this->serve($method, $Method, $params, $context);
      }
      $this->JSON = new JSON($Methods, $Reporter, $batch);
   }

   /**
    * Answer a raw MCP payload (JSON-RPC 2.0).
    *
    * @param string $payload The JSON text received.
    * @param mixed $context What belongs to this call (the client's session, its
    *        identity…), handed to every application closure and the Reporter.
    *
    * @return null|string The JSON response, or null when only notifications
    *         came in.
    */
   public function handle (string $payload, mixed $context = null): null|string
   {
      // ? `initialize` — or, with `stateless` on, a stateless request — must
      //   not be part of a batch: the whole batch is refused
      if (self::screen($payload, $this->stateless)) {
         return '{"jsonrpc":"2.0","id":null,"error":{"code":-32600,"message":"Invalid Request"}}';
      }

      // :
      return $this->JSON->handle($payload, $context);
   }

   /**
    * The revision to speak for a client's requested one: the same when this
    * server speaks it, the newest otherwise.
    *
    * @param mixed $requested The `protocolVersion` the client sent.
    *
    * @return string One of `MCP::VERSIONS`.
    */
   public static function negotiate (mixed $requested): string
   {
      return is_string($requested) && in_array($requested, self::VERSIONS, true)
         ? $requested
         : self::VERSIONS[0];
   }

   /**
    * Whether a payload is a batch carrying `initialize` — or, when `$stateless`
    * is on, a stateless request (its `params._meta` names the revision).
    */
   private static function screen (string $payload, bool $stateless): bool
   {
      // ? Only a batch that can name `initialize` or, stateless on, the
      //   revision key — literally or through a `\u` escape (the only one
      //   their letters have) — is decoded here; any other payload is
      //   decoded once
      if (
         JSON::detect($payload) === false
         || (
            str_contains($payload, 'initialize') === false
            && str_contains($payload, '\\u') === false
            && ($stateless === false || str_contains($payload, 'protocolVersion') === false)
         )
      ) {
         return false;
      }

      // !
      $requests = json_decode($payload, associative: true);

      // ? Invalid JSON: the dispatcher answers the Parse error
      if (is_array($requests) === false) {
         return false;
      }

      // @@
      foreach ($requests as $request) {
         // ? Not a request object: the dispatcher answers it
         if (is_array($request) === false) {
            continue;
         }
         if (($request['method'] ?? null) === 'initialize') {
            return true;
         }
         if ($stateless && self::detect($request['params'] ?? null) !== null) {
            return true;
         }
      }

      // :
      return false;
   }

   /**
    * An empty result (`[]` or `null`) becomes `{}`.
    */
   private static function shape (mixed $result): mixed
   {
      return $result === [] || $result === null ? new stdClass : $result;
   }

   /**
    * The `_meta` of a stateless request — params whose `_meta` object carries
    * the revision key — or null for a session request.
    *
    * @return null|array<int|string,mixed>
    */
   private static function detect (mixed $params): null|array
   {
      // !
      $meta = is_array($params) ? ($params['_meta'] ?? null) : null;

      // :
      return is_array($meta) && array_key_exists(self::REVISION, $meta) ? $meta : null;
   }

   /**
    * Whether a closure takes a stateless request's `_meta`: it declares
    * exactly one parameter after its `$arity` ones, untyped or typed to take
    * an array, and is neither variadic nor an internal function.
    */
   private static function inspect (Closure $Closure, int $arity): bool
   {
      // !
      $Function = new ReflectionFunction($Closure);

      // ?
      if (
         $Function->isInternal()
         || $Function->isVariadic()
         || $Function->getNumberOfParameters() !== $arity + 1
      ) {
         return false;
      }

      // !
      $Type = $Function->getParameters()[$arity]->getType();
      // ?: Untyped
      if ($Type === null) {
         return true;
      }
      $Types = $Type instanceof ReflectionUnionType ? $Type->getTypes() : [$Type];

      // @@
      foreach ($Types as $Named) {
         if (
            $Named instanceof ReflectionNamedType
            && in_array($Named->getName(), ['array', 'mixed', 'iterable'], true)
         ) {
            return true;
         }
      }

      // :
      return false;
   }

   /**
    * Call an application closure with its arguments — plus the request's
    * `_meta` when the request is stateless and the closure declares it.
    *
    * @param null|array<int|string,mixed> $meta
    */
   private static function invoke (Closure $Closure, bool $declared, null|array $meta, mixed ...$arguments): mixed
   {
      return $meta !== null && $declared
         ? $Closure(...$arguments, ...[$meta])
         : $Closure(...$arguments);
   }

   /**
    * A value's top level as JSON sends it: a `stdClass` as its members; any
    * other object — and, `$whole`, an array too — encoded by `json_encode()`
    * and decoded back (objects inside as `stdClass`), so it reads as a
    * session answer writes it; anything else as it is.
    *
    * @param bool $whole Read an array through JSON too: what is read is then
    *        what is sent, every object inside serialized once.
    *
    * @throws JsonException A value JSON cannot encode (a cycle, a pure enum,
    *         invalid UTF-8, deeper than 2048 levels).
    */
   private static function export (mixed $value, bool $whole = false): mixed
   {
      // ?: Not an object (nor, `$whole`, an array)
      if (is_object($value) === false && ($whole === false || is_array($value) === false)) {
         return $value;
      }
      // !
      if ($whole || $value instanceof stdClass === false) {
         // (deeper than the 512 levels `find()` searches, so a schema past
         //  them is read and then withheld, not failed)
         $value = json_decode(
            json_encode(
               $value,
               JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
               2048
            ),
            depth: 2048,
            flags: JSON_THROW_ON_ERROR
         );
      }

      // :
      return $value instanceof stdClass ? get_object_vars($value) : $value;
   }

   /**
    * Whether a JSON Schema uses `x-mcp-header` anywhere in it (any key of
    * that name, at any depth), objects read as JSON sends them. Deeper than
    * JSON's nesting bound counts as using it.
    *
    * @throws JsonException An object in it that JSON cannot encode.
    */
   private static function find (mixed $schema, int $depth = 0): bool
   {
      // ? Fail closed past the bound
      if ($depth > 512) {
         return true;
      }
      // !
      $schema = self::export($schema);
      // ?
      if (is_array($schema) === false) {
         return false;
      }

      // @@
      foreach ($schema as $key => $value) {
         if ($key === 'x-mcp-header' || self::find($value, $depth + 1)) {
            return true;
         }
      }

      // :
      return false;
   }

   /**
    * Answer one request in its era: a session request exactly as before; a
    * stateless one after its `_meta` is checked, its result normalized.
    *
    * @param Closure $Method `fn (array $params, mixed $context, null|array $meta): mixed`.
    * @param array<int|string,mixed> $params
    *
    * @throws Fault
    */
   private function serve (string $method, Closure $Method, array $params, mixed $context): mixed
   {
      // !
      $meta = $this->stateless && $method !== 'initialize' ? self::detect($params) : null;

      // ?: A session request
      if ($meta === null) {
         return self::shape($Method($params, $context, null));
      }

      // ? A method the stateless revision does not have
      if (isset(self::METHODS[$method]) === false) {
         throw new Fault(JSON::METHOD_NOT_FOUND, 'Method not found');
      }
      // ? The request metadata
      $revision = $meta[self::REVISION];
      $capabilities = $meta[self::CAPABILITIES] ?? null;
      if (is_string($revision) === false) {
         throw new Fault(JSON::INVALID_PARAMS, 'Invalid params: _meta io.modelcontextprotocol/protocolVersion must be a string');
      }
      // (an empty JSON array decodes like `{}` and passes as no capabilities)
      if (is_array($capabilities) === false || ($capabilities !== [] && array_is_list($capabilities))) {
         throw new Fault(JSON::INVALID_PARAMS, 'Invalid params: _meta io.modelcontextprotocol/clientCapabilities (object) is required');
      }
      if (in_array($revision, self::STATELESS, true) === false) {
         throw new Fault(self::UNSUPPORTED_VERSION, 'Unsupported protocol version', [
            'supported' => self::STATELESS,
            'requested' => $revision
         ]);
      }

      // @
      try {
         $result = $Method($params, $context, $meta);
      }
      catch (Fault $Fault) {
         // ?: An unknown resource is Invalid params on this revision
         if ($Fault->getCode() === self::RESOURCE_NOT_FOUND) {
            throw new Fault(JSON::INVALID_PARAMS, $Fault->getMessage(), $Fault->data);
         }

         throw $Fault;
      }

      // :
      return $this->normalize($method, $result);
   }

   /**
    * A stateless result as the revision wants it: an object with its
    * `resultType`, the server in its `_meta` and — for a cacheable one — its
    * cache hints.
    *
    * @return array<int|string,mixed>
    *
    * @throws UnexpectedValueException A result that is not an object, an
    *         unknown `resultType` or a `_meta` that is not an object.
    */
   private function normalize (string $method, mixed $result): array
   {
      // ! An object as JSON encodes it; an empty result is an object
      $result = self::export($result) ?? [];

      // ? A list or a scalar is no result object
      if (is_array($result) === false || ($result !== [] && array_is_list($result))) {
         throw new UnexpectedValueException("MCP: the {$method} result is not an object.");
      }

      // ! The result type: the application's when it gave one
      if (array_key_exists('resultType', $result) === false) {
         $result = ['resultType' => 'complete'] + $result;
      }
      else if (in_array($result['resultType'], ['complete', 'input_required'], true) === false) {
         throw new UnexpectedValueException("MCP: the {$method} result has an unknown resultType.");
      }
      // ! The cache hints of a complete cacheable result
      if (isset(self::CACHEABLE[$method]) && $result['resultType'] === 'complete') {
         $result['ttlMs'] = $this->TTL;
         $result['cacheScope'] = $this->scope;
      }
      // ! The server in `_meta`, merged: the application's keys win
      $meta = self::export($result['_meta'] ?? []);
      if (is_array($meta) === false || ($meta !== [] && array_is_list($meta))) {
         throw new UnexpectedValueException("MCP: the {$method} result _meta is not an object.");
      }
      if (array_key_exists(self::SERVER, $meta) === false) {
         $meta[self::SERVER] = ['name' => $this->name, 'version' => $this->version];
      }
      $result['_meta'] = $meta;

      // :
      return $result;
   }

   /**
    * Hand a failure to the Reporter, when there is one; an exception the
    * Reporter raises is dropped.
    *
    * @param array<string,mixed> $request
    */
   private function report (Throwable $Throwable, array $request, mixed $context): void
   {
      // ?
      if ($this->Reporter === null) {
         return;
      }

      // @
      try {
         ($this->Reporter)($Throwable, $request, $context);
      }
      catch (Throwable) {
         // ! Dropped: the answer still goes out
      }
   }

   /**
    * The capabilities this server declares, at `initialize` and at
    * `server/discover`.
    *
    * @return array<string,mixed>
    */
   private function advertise (): array
   {
      // !
      $capabilities = ['tools' => ['listChanged' => false]];
      if ($this->Resources !== null && $this->Reader !== null) {
         $capabilities['resources'] = ['listChanged' => false, 'subscribe' => false];
      }
      if ($this->Prompts !== null && $this->Prompter !== null) {
         $capabilities['prompts'] = ['listChanged' => false];
      }

      // :
      return $capabilities;
   }

   /**
    * `server/discover`: the stateless revisions, the capabilities and the
    * instructions (the cache hints and server info join in `normalize()`).
    *
    * @param null|array<int|string,mixed> $meta
    *
    * @return array<string,mixed>
    *
    * @throws Fault A session request (without the stateless `_meta`).
    */
   private function discover (null|array $meta): array
   {
      // ? Only a stateless request discovers
      if ($meta === null) {
         throw new Fault(JSON::INVALID_PARAMS, 'Invalid params: _meta io.modelcontextprotocol/protocolVersion is required');
      }

      // !
      $result = [
         'supportedVersions' => self::STATELESS,
         'capabilities' => $this->advertise()
      ];
      if ($this->instructions !== null) {
         $result['instructions'] = $this->instructions;
      }

      // :
      return $result;
   }

   /**
    * The tools — on a stateless request, without those using `x-mcp-header`
    * (each reported by name).
    *
    * @param null|array<int|string,mixed> $meta
    */
   private function list (mixed $context, null|array $meta, Closure $Lister, bool $declared): mixed
   {
      // !
      $tools = self::invoke($Lister, $declared, $meta, $context);

      // ?: A session request
      if ($meta === null) {
         return $tools;
      }
      // ! The tools read through JSON once: what is filtered is what is sent
      $tools = self::export($tools, whole: true);
      // ?: Nothing to filter
      if (is_array($tools) === false) {
         return $tools;
      }

      // @@
      $kept = [];
      foreach ($tools as $tool) {
         $fields = self::export($tool);
         $schema = is_array($fields) ? ($fields['inputSchema'] ?? null) : null;
         if (self::find($schema)) {
            $name = is_array($fields) && is_string($fields['name'] ?? null) ? $fields['name'] : '?';
            $this->report(
               new RuntimeException("MCP: the tool '{$name}' uses x-mcp-header, not supported on a stateless request: left out."),
               ['jsonrpc' => '2.0', 'method' => 'tools/list', 'params' => ['_meta' => $meta]],
               $context
            );

            continue;
         }

         $kept[] = $tool;
      }

      // :
      return $kept;
   }

   /**
    * @param array<int|string,mixed> $params
    *
    * @return array<string,mixed>
    */
   private function initialize (array $params, mixed $context): array
   {
      // !
      $revision = self::negotiate($params['protocolVersion'] ?? null);

      // @ The transport stores the revision in this call's session
      if ($this->Initializer !== null) {
         ($this->Initializer)($revision, $params, $context);
      }

      $result = [
         'protocolVersion' => $revision,
         'capabilities' => $this->advertise(),
         'serverInfo' => ['name' => $this->name, 'version' => $this->version]
      ];
      if ($this->instructions !== null) {
         $result['instructions'] = $this->instructions;
      }

      // :
      return $result;
   }

   /**
    * @param array<int|string,mixed> $params
    * @param mixed $context This call's context.
    * @param null|array<int|string,mixed> $meta A stateless request's `_meta`.
    * @param Closure $Lister The tools (a stateless call of a tool using `x-mcp-header` is refused).
    *
    * @return mixed
    *
    * @throws Fault
    */
   private function call (
      array $params, mixed $context, null|array $meta, Closure $Lister, bool $listed, bool $called
   ): mixed
   {
      // !
      $name = $params['name'] ?? null;
      $arguments = $params['arguments'] ?? [];

      // ?
      if (is_string($name) === false || $name === '' || is_array($arguments) === false) {
         throw new Fault(JSON::INVALID_PARAMS, 'Invalid params: name (string) and arguments (object) are required');
      }
      // ? A tool using `x-mcp-header` is unknown to a stateless request
      if ($meta !== null) {
         $tools = self::export(self::invoke($Lister, $listed, $meta, $context), whole: true);
         foreach (is_array($tools) ? $tools : [] as $tool) {
            $fields = self::export($tool);
            if (
               is_array($fields)
               && ($fields['name'] ?? null) === $name
               && self::find($fields['inputSchema'] ?? null)
            ) {
               throw new Fault(JSON::INVALID_PARAMS, "Unknown tool: {$name}");
            }
         }
      }

      // :
      return self::invoke($this->Caller, $called, $meta, $name, $arguments, $context);
   }

   /**
    * @param array<int|string,mixed> $params
    * @param mixed $context This call's context.
    * @param null|array<int|string,mixed> $meta A stateless request's `_meta`.
    * @param Closure $Reader `fn (string $URI, mixed $context): array`.
    *
    * @return array<string,mixed>
    *
    * @throws Fault
    */
   private function read (array $params, mixed $context, null|array $meta, Closure $Reader, bool $declared): array
   {
      // !
      $URI = $params['uri'] ?? null;

      // ?
      if (is_string($URI) === false || $URI === '') {
         throw new Fault(JSON::INVALID_PARAMS, 'Invalid params: uri (string) is required');
      }

      // :
      return ['contents' => self::invoke($Reader, $declared, $meta, $URI, $context)];
   }

   /**
    * @param array<int|string,mixed> $params
    * @param mixed $context This call's context.
    * @param null|array<int|string,mixed> $meta A stateless request's `_meta`.
    * @param Closure $Prompter `fn (string $name, array $arguments, mixed $context): mixed`.
    *
    * @return mixed
    *
    * @throws Fault
    */
   private function prompt (array $params, mixed $context, null|array $meta, Closure $Prompter, bool $declared): mixed
   {
      // !
      $name = $params['name'] ?? null;
      $arguments = $params['arguments'] ?? [];

      // ?
      if (is_string($name) === false || $name === '' || is_array($arguments) === false) {
         throw new Fault(JSON::INVALID_PARAMS, 'Invalid params: name (string) and arguments (object) are required');
      }

      // :
      return self::invoke($Prompter, $declared, $meta, $name, $arguments, $context);
   }
}
