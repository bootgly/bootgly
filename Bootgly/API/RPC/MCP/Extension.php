<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\MCP;


use function array_is_list;
use function is_string;
use function preg_match;
use Closure;
use InvalidArgumentException;


/**
 * An MCP protocol extension a server offers: its capability key and
 * settings, the methods it adds, the eras it serves and — when it serves
 * resources of its own — the URI prefixes it owns and the Reader of them.
 * Given to the server through `RPC\MCP`'s `Extensions:` argument, which
 * merges its methods into the server's and advertises it under
 * `capabilities.extensions` (`{key: settings}`).
 *
 * An extension serves the stateless revision only, unless `legacy` is on:
 * then it is also advertised by `initialize` — the informal practice of the
 * session revisions, outside their schema — and its methods answer session
 * requests too. A method called in an era the extension does not serve is
 * an unknown method.
 *
 * Each method is `fn (array $params, mixed $context): mixed` — the request
 * params and the call's context, as every closure of `RPC\MCP` gets them —
 * plus, when declared, a stateless request's `_meta` as one more parameter
 * (as `RPC\MCP` passes it to its own closures). Its result is answered as
 * any result of that era: `[]` or `null` as `{}`; on a stateless request
 * with `resultType: "complete"` unless it carries one of its own (`complete`,
 * `input_required` or one an extension declares in `types`).
 *
 * The class is not final: a ready-made extension (`Skills`) builds its
 * methods and hands them to this constructor.
 */
class Extension
{
   // * Config
   /** The capability key, `{prefix}/{name}` (e.g. `io.modelcontextprotocol/skills`). */
   public private(set) string $key;
   /**
    * The capability settings advertised under the key — an object; `[]` is
    * sent as `{}`.
    *
    * @var array<int|string,mixed>
    */
   public private(set) array $settings;
   /**
    * Whether the session revisions (`initialize`) are served too; off, the
    * extension serves the stateless revision only.
    */
   public private(set) bool $legacy;
   /**
    * The result types this extension adds (e.g. `task`), accepted beside
    * `complete` and `input_required` on a stateless result.
    *
    * @var array<int,string>
    */
   public private(set) array $types;
   /**
    * `ttlMs` of a stateless `resources/read` this extension answers, in
    * milliseconds.
    */
   public private(set) int $TTL;
   /**
    * `cacheScope` of a stateless `resources/read` this extension answers:
    * `private` or `public` — shared across authorization contexts.
    */
   public private(set) string $scope;

   // * Data
   /**
    * The methods, by name: `fn (array $params, mixed $context): mixed`.
    *
    * @var array<string,Closure>
    */
   public private(set) array $Methods;
   /**
    * The URI prefixes whose resources only this extension answers (e.g.
    * `skill://`), through its `Reader` — the scheme and authority matched
    * without regard to letter case (`SKILL://…` is the extension's too), the
    * rest of the prefix exactly. Two extensions cannot own prefixes some URI
    * falls under both.
    *
    * @var array<int,string>
    */
   public private(set) array $prefixes;
   /**
    * Reads a resource under a prefix this extension owns:
    * `fn (string $URI, mixed $context): array|false` — the contents, or
    * `false` for a URI it does not serve (answered as an unknown resource).
    */
   public private(set) null|Closure $Reader;


   /**
    * @param string $key The capability key, `{prefix}/{name}`.
    * @param array<mixed> $settings The capability settings: an object (`[]` is sent as `{}`).
    * @param array<mixed> $Methods The methods: Closures by name.
    * @param bool $legacy Serve the session revisions too (advertised by `initialize`).
    * @param array<mixed> $prefixes The URI prefixes this extension owns (with `Reader`): a list of strings.
    * @param null|Closure $Reader `fn (string $URI, mixed $context): array|false` — read an owned resource.
    * @param array<mixed> $types The result types this extension adds: a list of strings.
    * @param int $TTL `ttlMs` of an owned resource read, in milliseconds.
    * @param string $scope `cacheScope` of an owned resource read: `private` or `public`.
    *
    * @throws InvalidArgumentException A malformed key, settings that are not
    *         an object, a method that is not a named Closure, prefixes without
    *         a Reader (or a Reader without prefixes), an empty prefix or
    *         type, a negative `$TTL` or a `$scope` other than `private` or
    *         `public`.
    */
   public function __construct (
      string $key,
      array $settings = [],
      array $Methods = [],
      bool $legacy = false,
      array $prefixes = [],
      null|Closure $Reader = null,
      array $types = [],
      int $TTL = 0,
      string $scope = 'private'
   )
   {
      // ? The key, as the `_meta` key rules name one: dot-separated labels, a slash, a name
      if (
         preg_match(
            '#\A(?:[A-Za-z](?:[A-Za-z0-9-]*[A-Za-z0-9])?\.)*[A-Za-z](?:[A-Za-z0-9-]*[A-Za-z0-9])?/[A-Za-z0-9](?:[A-Za-z0-9._-]*[A-Za-z0-9])?\z#',
            $key
         ) !== 1
      ) {
         throw new InvalidArgumentException("MCP Extension: the key '{$key}' must be '{prefix}/{name}'.");
      }
      // ? The settings: an object (a list is no object)
      if ($settings !== [] && array_is_list($settings)) {
         throw new InvalidArgumentException("MCP Extension '{$key}': the settings must be an object, not a list.");
      }
      // ? The methods: Closures by name
      $Named = [];
      foreach ($Methods as $method => $Method) {
         if (is_string($method) === false || $method === '' || $Method instanceof Closure === false) {
            throw new InvalidArgumentException("MCP Extension '{$key}': each method must be a Closure under a name.");
         }
         $Named[$method] = $Method;
      }
      // ? The owned prefixes go with their Reader
      if (($prefixes === []) !== ($Reader === null)) {
         throw new InvalidArgumentException("MCP Extension '{$key}': owned URI prefixes and a Reader go together.");
      }
      $owned = [];
      foreach ($prefixes as $prefix) {
         if (is_string($prefix) === false || $prefix === '') {
            throw new InvalidArgumentException("MCP Extension '{$key}': each prefix must be a non-empty string.");
         }
         $owned[] = $prefix;
      }
      $added = [];
      foreach ($types as $type) {
         if (is_string($type) === false || $type === '') {
            throw new InvalidArgumentException("MCP Extension '{$key}': each result type must be a non-empty string.");
         }
         $added[] = $type;
      }
      if ($TTL < 0) {
         throw new InvalidArgumentException("MCP Extension '{$key}': the cache TTL cannot be negative ({$TTL}).");
      }
      if ($scope !== 'private' && $scope !== 'public') {
         throw new InvalidArgumentException("MCP Extension '{$key}': the cache scope must be 'private' or 'public' ('{$scope}').");
      }

      // * Config
      $this->key = $key;
      $this->settings = $settings;
      $this->legacy = $legacy;
      $this->types = $added;
      $this->TTL = $TTL;
      $this->scope = $scope;

      // * Data
      $this->Methods = $Named;
      $this->prefixes = $owned;
      $this->Reader = $Reader;
   }
}
