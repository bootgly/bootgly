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
use function array_key_exists;
use function in_array;
use function is_array;
use function is_bool;
use function is_string;
use function preg_match;
use function preg_split;
use function str_contains;
use function str_starts_with;
use function strpos;
use function strtolower;
use function strtr;
use function substr;
use function trim;
use function urldecode;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Data\URI;
use Bootgly\API\Security\OAuth\Endpoint;
use Bootgly\API\Security\OAuth\Failure;
use Bootgly\API\Security\OAuth\Failure\Kinds;


/**
 * RFC 8414 OAuth 2.0 Authorization Server Metadata document.
 *
 * Enforces OAuth 2.1 security invariants at parse time:
 * - RFC 8414 §3.3 exact `issuer` equality against the expected issuer URI;
 * - mandatory PKCE `S256` support in `code_challenge_methods_supported`
 *   (servers omitting it or advertising only `plain` are refused);
 * - valid absolute HTTPS (or explicitly allowed HTTP) endpoint URIs without
 *   userinfo or fragments.
 */
final class Server
{
   /** OAuth 2.1 / JAR authorization-request parameters forbidden inside `authorization_endpoint`'s static query string. */
   public const array RESERVED = [
      'response_type',
      'client_id',
      'redirect_uri',
      'code_challenge',
      'code_challenge_method',
      'state',
      'resource',
      'scope',
      'request',
      'request_uri',
      'response_mode',
   ];
   /** Maximum iterative percent-decoding passes on a query parameter name. */
   private const int DECODE_PASSES = 4;

   // * Config
   /**
    * Verified authorization server `issuer` URI.
    */
   public private(set) string $issuer;
   /**
    * Verified `authorization_endpoint` URI.
    */
   public private(set) string $authorization;
   /**
    * Verified `token_endpoint` URI.
    */
   public private(set) string $token;
   /**
    * Optional RFC 7591 `registration_endpoint` URI.
    */
   public private(set) null|string $registration;
   /**
    * Optional `jwks_uri`.
    */
   public private(set) null|string $JWKS;
   /**
    * Advertised `code_challenge_methods_supported` (guaranteed to contain `S256`).
    *
    * @var list<string>
    */
   public private(set) array $challengeMethods;
   /**
    * Advertised `token_endpoint_auth_methods_supported` (RFC 8414 §2 default: `['client_secret_basic']`).
    *
    * @var list<string>
    */
   public private(set) array $authMethods;
   /**
    * Advertised `grant_types_supported`.
    *
    * @var list<string>
    */
   public private(set) array $grantTypes;
   /**
    * Advertised `response_types_supported`.
    *
    * @var list<string>
    */
   public private(set) array $responseTypes;
   /**
    * Optional `scopes_supported`.
    *
    * @var list<string>
    */
   public private(set) array $scopes;
   /**
    * Whether the server advertises RFC 9207 `authorization_response_iss_parameter_supported`.
    */
   public private(set) bool $issuerResponse;
   /**
    * Full decoded RFC 8414 metadata object.
    *
    * @var array<string,mixed>
    */
   public private(set) array $raw;
   /**
    * Whether this authorization server metadata was discovered from (or tainted
    * by) a globally routable public origin, preventing post-discovery `POST`
    * pivots to non-public IPs even when `Remote::$private` is enabled.
    */
   public private(set) bool $public;


   /**
    * Create a validated Authorization Server Metadata snapshot.
    *
    * @param string $issuer Verified `issuer` URI.
    * @param string $authorization Verified `authorization_endpoint` URI.
    * @param string $token Verified `token_endpoint` URI.
    * @param null|string $registration Optional `registration_endpoint` URI.
    * @param null|string $JWKS Optional `jwks_uri`.
    * @param list<string> $challengeMethods Supported PKCE challenge methods (must contain `S256`).
    * @param list<string> $authMethods Supported token-endpoint auth methods.
    * @param list<string> $grantTypes Supported grant types.
    * @param list<string> $responseTypes Supported response types.
    * @param list<string> $scopes Optional supported scopes.
    * @param bool $issuerResponse RFC 9207 `authorization_response_iss_parameter_supported`.
    * @param array<string,mixed> $raw Raw decoded metadata document.
    * @param bool $public Whether discovery originated from a public IP address.
    */
   public function __construct (
      string $issuer,
      string $authorization,
      string $token,
      null|string $registration = null,
      null|string $JWKS = null,
      array $challengeMethods = ['S256'],
      array $authMethods = ['client_secret_basic'],
      array $grantTypes = ['authorization_code', 'refresh_token'],
      array $responseTypes = ['code'],
      array $scopes = [],
      bool $issuerResponse = false,
      array $raw = [],
      bool $public = false
   )
   {
      // ? Core OAuth 2.1 invariants
      if ($issuer === '' || $authorization === '' || $token === '') {
         throw new InvalidArgumentException('Authorization server metadata requires issuer, authorization and token endpoints.');
      }
      if (in_array('S256', $challengeMethods, true) === false) {
         throw new InvalidArgumentException('Authorization server metadata must support PKCE S256.');
      }

      // * Config
      $this->issuer = $issuer;
      $this->authorization = $authorization;
      $this->token = $token;
      $this->registration = $registration;
      $this->JWKS = $JWKS;
      $this->challengeMethods = $challengeMethods;
      $this->authMethods = $authMethods;
      $this->grantTypes = $grantTypes;
      $this->responseTypes = $responseTypes;
      $this->scopes = $scopes;
      $this->issuerResponse = $issuerResponse;
      $this->raw = $raw;
      $this->public = $public;
   }

   /**
    * Parse and validate a decoded RFC 8414 Authorization Server Metadata object.
    *
    * @param array<string,mixed> $data Decoded JSON object.
    * @param string $issuer Expected authorization server issuer URI.
    * @param bool $insecure Allow `http://` endpoints (for local development/tests only).
    * @param bool $public Whether discovery originated from a public IP address.
    *
    * @throws Failure `Discovery` when issuer mismatches, PKCE `S256` is absent, or endpoints are invalid.
    */
   public static function parse (
      array $data,
      #[SensitiveParameter] string $issuer,
      bool $insecure = false,
      bool $public = false
   ): self
   {
      // ? Validate expected issuer
      try {
         Endpoint::validate($issuer, $insecure, query: false);
      }
      catch (InvalidArgumentException) {
         throw new Failure(Kinds::Discovery, 'Expected authorization server issuer URI is invalid.');
      }

      // ? RFC 8414 §3.3 exact `issuer` equality (no normalization or folding)
      $advertised = $data['issuer'] ?? null;
      if (is_string($advertised) === false || $advertised !== $issuer) {
         throw new Failure(Kinds::Discovery, 'Authorization server metadata issuer does not match the expected issuer.');
      }

      // ! An https:// issuer must never downgrade endpoints to http:// even under insecure: true
      $allowHttp = $insecure && str_starts_with(strtolower($issuer), 'http://');

      // ? Mandatory OAuth 2.1 PKCE S256 support — refuse servers omitting it or advertising only plain
      if (array_key_exists('code_challenge_methods_supported', $data) === false) {
         throw new Failure(Kinds::Discovery, 'Authorization server metadata omits code_challenge_methods_supported (PKCE S256 is required).');
      }
      $challengeMethods = self::collect($data, 'code_challenge_methods_supported');
      if (in_array('S256', $challengeMethods, true) === false) {
         throw new Failure(Kinds::Discovery, 'Authorization server does not advertise required PKCE S256 support.');
      }

      // ? Required endpoints
      $authorization = self::require($data, 'authorization_endpoint', $allowHttp);
      if (self::verify($authorization) === false) {
         throw new Failure(Kinds::Discovery, 'Authorization server metadata authorization_endpoint must not contain reserved OAuth query parameters.');
      }
      $token = self::require($data, 'token_endpoint', $allowHttp);

      // ! Optional endpoints
      $registration = self::pick($data, 'registration_endpoint', $allowHttp);
      $JWKS = self::pick($data, 'jwks_uri', $allowHttp);

      // ! Response types (if advertised, must support authorization code)
      $responseTypes = array_key_exists('response_types_supported', $data)
         ? self::collect($data, 'response_types_supported')
         : ['code'];
      if (in_array('code', $responseTypes, true) === false) {
         throw new Failure(Kinds::Discovery, 'Authorization server does not support the authorization code response type.');
      }

      // ! Grant types (RFC 8414 §2 default: ["authorization_code", "implicit"])
      $grantTypes = array_key_exists('grant_types_supported', $data)
         ? self::collect($data, 'grant_types_supported')
         : ['authorization_code', 'implicit'];
      if (in_array('authorization_code', $grantTypes, true) === false) {
         throw new Failure(Kinds::Discovery, 'Authorization server does not support the authorization_code grant type.');
      }

      // ! Token endpoint auth methods (RFC 8414 §2 default: ["client_secret_basic"])
      $authMethods = array_key_exists('token_endpoint_auth_methods_supported', $data)
         ? self::collect($data, 'token_endpoint_auth_methods_supported')
         : ['client_secret_basic'];
      if ($authMethods === []) {
         throw new Failure(Kinds::Discovery, 'Authorization server metadata token_endpoint_auth_methods_supported must not be empty.');
      }

      // ! Optional RFC 9207 `authorization_response_iss_parameter_supported`
      $issuerResponse = false;
      if (array_key_exists('authorization_response_iss_parameter_supported', $data)) {
         if (is_bool($data['authorization_response_iss_parameter_supported']) === false) {
            throw new Failure(Kinds::Discovery, 'Authorization server metadata authorization_response_iss_parameter_supported must be a boolean.');
         }
         $issuerResponse = $data['authorization_response_iss_parameter_supported'];
      }

      // ! Optional `scopes_supported`
      $scopes = array_key_exists('scopes_supported', $data)
         ? self::collect($data, 'scopes_supported')
         : [];

      // :
      return new self(
         issuer: $advertised,
         authorization: $authorization,
         token: $token,
         registration: $registration,
         JWKS: $JWKS,
         challengeMethods: $challengeMethods,
         authMethods: $authMethods,
         grantTypes: $grantTypes,
         responseTypes: $responseTypes,
         scopes: $scopes,
         issuerResponse: $issuerResponse,
         raw: $data,
         public: $public
      );
   }

   /**
    * Verify that an `authorization_endpoint` URI does not pre-set reserved
    * OAuth 2.1 authorization-request query parameters — including `&`/`;`
    * separators, percent-encoded names, leading/trailing spaces, `.`-to-`_`
    * mangling and `[]` array bracket notation.
    */
   public static function verify (#[SensitiveParameter] string $authorization): bool
   {
      // !
      $Parsed = URI::parse($authorization);
      if ($Parsed === null) {
         return false;
      }
      if ($Parsed->query === null || $Parsed->query === '') {
         return true;
      }

      $pairs = preg_split('/[&;]/', $Parsed->query);
      if ($pairs === false) {
         return false;
      }

      // @@
      foreach ($pairs as $pair) {
         if ($pair === '') {
            continue;
         }
         $equals = strpos($pair, '=');
         $raw = $equals === false ? $pair : substr($pair, 0, $equals);
         if (str_contains($raw, '%') && preg_match('/%(?![0-9A-Fa-f]{2})/', $raw) === 1) {
            return false;
         }

         $decoded = $raw;
         for ($pass = 0; $pass <= self::DECODE_PASSES; $pass++) {
            if (preg_match('/[\x00-\x1F\x7F]/', $decoded) === 1) {
               return false;
            }
            $next = urldecode($decoded);
            if ($next === $decoded) {
               break;
            }
            if ($pass === self::DECODE_PASSES) {
               return false;
            }
            $decoded = $next;
         }

         $exact = strtolower($decoded);
         $bracket = strpos($decoded, '[');
         $base = $bracket === false ? $decoded : substr($decoded, 0, $bracket);
         $mangledBase = strtolower(strtr(trim($base), ['.' => '_', ' ' => '_']));
         $mangledFull = strtolower(strtr(trim($decoded), ['.' => '_', ' ' => '_', '[' => '_']));
         if (
            in_array($exact, self::RESERVED, true)
            || in_array($mangledBase, self::RESERVED, true)
            || in_array($mangledFull, self::RESERVED, true)
         ) {
            return false;
         }
      }

      // :
      return true;
   }

   /**
    * Validate a required endpoint URI field.
    *
    * @param array<string,mixed> $data
    *
    * @throws Failure `Discovery` when missing or invalid.
    */
   private static function require (array $data, string $field, bool $insecure): string
   {
      // !
      $value = $data[$field] ?? null;
      if (is_string($value) === false || $value === '') {
         throw new Failure(Kinds::Discovery, "Authorization server metadata is missing {$field}.");
      }
      try {
         return Endpoint::validate($value, $insecure, query: true);
      }
      catch (InvalidArgumentException) {
         throw new Failure(Kinds::Discovery, "Authorization server metadata {$field} is not a valid endpoint URI.");
      }
   }

   /**
    * Validate an optional endpoint URI field.
    *
    * @param array<string,mixed> $data
    *
    * @throws Failure `Discovery` when present with an invalid URI.
    */
   private static function pick (array $data, string $field, bool $insecure): null|string
   {
      // ?:
      if (isset($data[$field]) === false) {
         return null;
      }

      $value = $data[$field];
      if (is_string($value) === false || $value === '') {
         throw new Failure(Kinds::Discovery, "Authorization server metadata {$field} must be a non-empty URI string.");
      }
      try {
         return Endpoint::validate($value, $insecure, query: true);
      }
      catch (InvalidArgumentException) {
         throw new Failure(Kinds::Discovery, "Authorization server metadata {$field} is not a valid endpoint URI.");
      }
   }

   /**
    * Validate a JSON array-of-strings metadata member.
    *
    * @param array<string,mixed> $data
    *
    * @return list<string>
    *
    * @throws Failure `Discovery` when not a list of non-empty strings.
    */
   private static function collect (array $data, string $field): array
   {
      // !
      $value = $data[$field] ?? null;
      if (is_array($value) === false || array_is_list($value) === false) {
         throw new Failure(Kinds::Discovery, "Authorization server metadata {$field} must be a list of strings.");
      }

      $items = [];
      foreach ($value as $item) {
         if (is_string($item) === false || $item === '') {
            throw new Failure(Kinds::Discovery, "Authorization server metadata {$field} entries must be non-empty strings.");
         }

         $items[] = $item;
      }

      // :
      return $items;
   }
}
