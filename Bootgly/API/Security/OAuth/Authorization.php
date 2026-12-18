<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Security\OAuth;


use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;


/**
 * In-flight OAuth 2.1 authorization-code + PKCE (`S256`) request state.
 *
 * The application sends the user-agent to `$URI` and keeps this object (or its
 * fields, encrypted) across the browser redirect so `OAuth::exchange()` can
 * verify `state`, enforce RFC 9207 `iss`, and present the PKCE `code_verifier`
 * and RFC 8707 `resource` at the token endpoint.
 *
 * `$URI`, `$state` and `$verifier` carry secrets and never appear in debug
 * dumps or exception traces.
 */
final class Authorization
{
   use Redactable;


   // * Config
   /**
    * Complete authorization request URL to open in the user-agent.
    * Masked in debug dumps because its query string carries `$state`.
    */
   #[Secret]
   public private(set) string $URI;
   /**
    * CSPRNG CSRF `state` token bound to this authorization attempt.
    */
   #[Secret]
   public private(set) string $state;
   /**
    * RFC 7636 PKCE `code_verifier` to send at the token endpoint.
    */
   #[Secret]
   public private(set) string $verifier;
   /**
    * RFC 7636 PKCE `code_challenge` (`S256` digest of `$verifier`).
    */
   public private(set) string $challenge;
   /**
    * Redirect URI sent in the authorization request and re-sent at token exchange.
    */
   public private(set) string $redirect;
   /**
    * Canonical RFC 8707 target protected-resource identifier.
    */
   public private(set) string $resource;
   /**
    * Expected authorization server issuer identifier (RFC 8414 / RFC 9207).
    */
   public private(set) string $issuer;
   /**
    * Whether the authorization server advertised RFC 9207 `iss` support and
    * therefore MUST include `iss` in the authorization callback.
    */
   public private(set) bool $issuerRequired;
   /**
    * Requested scopes, deduplicated in request order.
    *
    * @var list<string>
    */
   public private(set) array $scopes;

   // * Metadata
   /**
    * PKCE code challenge method — always `S256` in OAuth 2.1.
    */
   public private(set) string $method = 'S256';


   /**
    * Create an in-flight OAuth 2.1 authorization request snapshot.
    *
    * @param string $URI Complete authorization URL for the user-agent.
    * @param string $state CSPRNG CSRF `state` value.
    * @param string $verifier PKCE `code_verifier`.
    * @param string $challenge PKCE `S256` `code_challenge`.
    * @param string $redirect Registered `redirect_uri`.
    * @param string $resource Canonical RFC 8707 resource identifier.
    * @param string $issuer Expected authorization server issuer URI.
    * @param bool $issuerRequired Whether callback MUST include RFC 9207 `iss`.
    * @param array<int,string> $scopes Requested scopes.
    *
    * @throws InvalidArgumentException When required fields are empty or malformed.
    */
   public function __construct (
      #[SensitiveParameter] string $URI,
      #[SensitiveParameter] string $state,
      #[SensitiveParameter] string $verifier,
      string $challenge,
      #[SensitiveParameter] string $redirect,
      #[SensitiveParameter] string $resource,
      #[SensitiveParameter] string $issuer,
      bool $issuerRequired = false,
      array $scopes = []
   )
   {
      // ? Required fields
      if ($URI === '') {
         throw new InvalidArgumentException('OAuth authorization URI must not be empty.');
      }
      if ($state === '') {
         throw new InvalidArgumentException('OAuth authorization state must not be empty.');
      }
      if ($verifier === '') {
         throw new InvalidArgumentException('OAuth PKCE verifier must not be empty.');
      }
      if ($challenge === '') {
         throw new InvalidArgumentException('OAuth PKCE challenge must not be empty.');
      }
      if ($redirect === '') {
         throw new InvalidArgumentException('OAuth redirect URI must not be empty.');
      }
      if ($resource === '') {
         throw new InvalidArgumentException('OAuth resource identifier must not be empty.');
      }
      if ($issuer === '') {
         throw new InvalidArgumentException('OAuth issuer identifier must not be empty.');
      }

      $normalized = [];
      $seen = [];
      foreach ($scopes as $scope) {
         if ($scope === '') {
            throw new InvalidArgumentException('OAuth scopes must be non-empty strings.');
         }
         if (isset($seen[$scope]) === false) {
            $seen[$scope] = true;
            $normalized[] = $scope;
         }
      }

      // * Config
      $this->URI = $URI;
      $this->state = $state;
      $this->verifier = $verifier;
      $this->challenge = $challenge;
      $this->redirect = $redirect;
      $this->resource = $resource;
      $this->issuer = $issuer;
      $this->issuerRequired = $issuerRequired;
      $this->scopes = $normalized;
   }
}
