<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Security\OAuth\Metadata;


use function array_is_list;
use function is_array;
use function is_string;
use function str_starts_with;
use function strtolower;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\API\Security\OAuth\Endpoint;
use Bootgly\API\Security\OAuth\Failure;
use Bootgly\API\Security\OAuth\Failure\Kinds;


/**
 * RFC 9728 OAuth 2.0 Protected Resource Metadata document.
 *
 * Validated against the requested protected resource URL per RFC 9728 §3.3
 * before any advertised authorization server is trusted.
 */
final class Resource
{
   // * Config
   /**
    * Protected resource identifier advertised in the metadata (`resource`).
    */
   public private(set) string $resource;
   /**
    * Validated authorization server issuer URIs (`authorization_servers`).
    *
    * @var list<string>
    */
   public private(set) array $servers;
   /**
    * Optional scopes supported by the protected resource (`scopes_supported`).
    *
    * @var list<string>
    */
   public private(set) array $scopes;
   /**
    * Optional Bearer token presentation methods (`bearer_methods_supported`).
    *
    * @var list<string>
    */
   public private(set) array $bearerMethods;
   /**
    * Optional human-readable protected resource name (`resource_name`).
    */
   public private(set) null|string $name;
   /**
    * Full decoded RFC 9728 metadata object.
    *
    * @var array<string,mixed>
    */
   public private(set) array $raw;


   /**
    * Create a validated Protected Resource Metadata snapshot.
    *
    * @param string $resource Advertised `resource` identifier.
    * @param list<string> $servers Validated `authorization_servers` issuer URIs.
    * @param list<string> $scopes Optional `scopes_supported`.
    * @param list<string> $bearerMethods Optional `bearer_methods_supported`.
    * @param null|string $name Optional `resource_name`.
    * @param array<string,mixed> $raw Raw decoded metadata document.
    */
   public function __construct (
      string $resource,
      array $servers,
      array $scopes = [],
      array $bearerMethods = [],
      null|string $name = null,
      array $raw = []
   )
   {
      // ?
      if ($resource === '') {
         throw new InvalidArgumentException('Protected resource metadata requires a non-empty resource.');
      }
      if ($servers === []) {
         throw new InvalidArgumentException('Protected resource metadata requires at least one authorization server.');
      }

      // * Config
      $this->resource = $resource;
      $this->servers = $servers;
      $this->scopes = $scopes;
      $this->bearerMethods = $bearerMethods;
      $this->name = $name;
      $this->raw = $raw;
   }

   /**
    * Parse and validate a decoded RFC 9728 Protected Resource Metadata object.
    *
    * Enforces RFC 9728 §3.3 `resource` matching against `$resource` and
    * validates every entry in `authorization_servers` as an absolute HTTPS
    * issuer URI (or HTTP when `$insecure`) without userinfo, query or fragment.
    *
    * @param array<string,mixed> $data Decoded JSON object.
    * @param string $resource Target protected resource URL requested by the caller.
    * @param bool $root Whether the document came from the root well-known fallback.
    * @param bool $insecure Allow `http://` URIs (for local development/tests only).
    *
    * @throws Failure `Discovery` when validation fails.
    */
   public static function parse (
      array $data,
      #[SensitiveParameter] string $resource,
      bool $root = false,
      bool $insecure = false
   ): self
   {
      // ! An https:// resource must never downgrade to http:// metadata or issuers even under insecure: true
      $allowHttp = $insecure && str_starts_with(strtolower($resource), 'http://');

      // ? Required `resource` field + RFC 9728 §3.3 exact identity validation
      $advertised = $data['resource'] ?? null;
      if (is_string($advertised) === false || $advertised === '') {
         throw new Failure(Kinds::Discovery, 'Protected resource metadata is missing a valid resource identifier.');
      }
      if (Endpoint::match($resource, $advertised, $root, $allowHttp) === false) {
         throw new Failure(Kinds::Discovery, 'Protected resource metadata resource does not match the requested resource.');
      }

      // ? Required non-empty `authorization_servers` issuer list
      $rawServers = $data['authorization_servers'] ?? null;
      if (is_array($rawServers) === false || $rawServers === [] || array_is_list($rawServers) === false) {
         throw new Failure(Kinds::Discovery, 'Protected resource metadata must advertise at least one authorization server.');
      }

      $servers = [];
      $seen = [];
      // @@
      foreach ($rawServers as $entry) {
         if (is_string($entry) === false || $entry === '') {
            throw new Failure(Kinds::Discovery, 'Protected resource metadata contains a non-string authorization server.');
         }
         try {
            Endpoint::validate($entry, $allowHttp, query: false);
         }
         catch (InvalidArgumentException) {
            throw new Failure(Kinds::Discovery, 'Protected resource metadata contains an invalid authorization server issuer URI.');
         }
         if (isset($seen[$entry]) === false) {
            $seen[$entry] = true;
            $servers[] = $entry;
         }
      }

      // ! Optional `scopes_supported`
      $scopes = self::collect($data, 'scopes_supported');
      // ! Optional `bearer_methods_supported`
      $bearerMethods = self::collect($data, 'bearer_methods_supported');
      // ! Optional `resource_name`
      $name = $data['resource_name'] ?? null;
      if ($name !== null && is_string($name) === false) {
         throw new Failure(Kinds::Discovery, 'Protected resource metadata resource_name must be a string.');
      }

      // :
      return new self(
         resource: $advertised,
         servers: $servers,
         scopes: $scopes,
         bearerMethods: $bearerMethods,
         name: $name,
         raw: $data
      );
   }

   /**
    * Validate an optional JSON array-of-strings metadata member.
    *
    * @param array<string,mixed> $data
    *
    * @return list<string>
    *
    * @throws Failure `Discovery` when present with a non-list or non-string element.
    */
   private static function collect (array $data, string $field): array
   {
      // ?:
      if (isset($data[$field]) === false) {
         return [];
      }

      $value = $data[$field];
      if (is_array($value) === false || array_is_list($value) === false) {
         throw new Failure(Kinds::Discovery, "Protected resource metadata {$field} must be a list of strings.");
      }

      $items = [];
      foreach ($value as $item) {
         if (is_string($item) === false || $item === '') {
            throw new Failure(Kinds::Discovery, "Protected resource metadata {$field} entries must be non-empty strings.");
         }

         $items[] = $item;
      }

      // :
      return $items;
   }
}
