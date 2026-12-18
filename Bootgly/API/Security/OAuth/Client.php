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


use function in_array;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;


/**
 * OAuth 2.1 client credentials (statically configured or obtained via RFC 7591
 * Dynamic Client Registration).
 *
 * `$secret` and `$registrationToken` are masked in every debug dump;
 * `$registrationURI` has any URL userinfo redacted.
 */
final class Client
{
   use Redactable;


   /** Supported token-endpoint client authentication methods. */
   public const array AUTHENTICATION_METHODS = [
      'none',
      'client_secret_basic',
      'client_secret_post',
   ];

   // * Config
   /**
    * OAuth `client_id`.
    */
   public private(set) string $id;
   /**
    * OAuth `client_secret` for confidential clients; `null` for public clients.
    */
   #[Secret]
   public private(set) null|string $secret;
   /**
    * `token_endpoint_auth_method`: `none`, `client_secret_basic` or `client_secret_post`.
    */
   public private(set) string $authentication;
   /**
    * Registered `redirect_uris`.
    *
    * @var list<string>
    */
   public private(set) array $redirects;
   /**
    * Optional human-readable `client_name`.
    */
   public private(set) null|string $name;
   /**
    * Optional RFC 7591 `client_id_issued_at` Unix timestamp.
    */
   public private(set) null|int $issued;
   /**
    * Optional RFC 7591 `client_secret_expires_at` Unix timestamp (`0` = does not expire).
    */
   public private(set) null|int $expires;
   /**
    * Optional RFC 7592 `registration_access_token`.
    */
   #[Secret]
   public private(set) null|string $registrationToken;
   /**
    * Optional RFC 7592 `registration_client_uri`.
    */
   #[Secret(URI: true)]
   public private(set) null|string $registrationURI;

   // * Metadata
   /**
    * Whether this client authenticates confidentially with a `client_secret`.
    */
   public bool $confidential {
      get => $this->authentication !== 'none' && $this->secret !== null && $this->secret !== '';
   }


   /**
    * Create an OAuth 2.1 client credentials snapshot.
    *
    * @param string $id OAuth `client_id`.
    * @param null|string $secret OAuth `client_secret`, or `null` for a public client.
    * @param null|string $authentication Token-endpoint authentication method (`null` chooses
    *        `client_secret_basic` when `$secret` is given, `none` otherwise).
    * @param array<int,string> $redirects Registered `redirect_uris`.
    * @param null|string $name Optional `client_name`.
    * @param null|int $issued Optional `client_id_issued_at` timestamp.
    * @param null|int $expires Optional `client_secret_expires_at` timestamp.
    * @param null|string $registrationToken Optional RFC 7592 `registration_access_token`.
    * @param null|string $registrationURI Optional RFC 7592 `registration_client_uri`.
    *
    * @throws InvalidArgumentException When credentials or auth method are inconsistent.
    */
   public function __construct (
      string $id,
      #[SensitiveParameter] null|string $secret = null,
      null|string $authentication = null,
      array $redirects = [],
      null|string $name = null,
      null|int $issued = null,
      null|int $expires = null,
      #[SensitiveParameter] null|string $registrationToken = null,
      #[SensitiveParameter] null|string $registrationURI = null
   )
   {
      // ? Client identifier
      if ($id === '') {
         throw new InvalidArgumentException('OAuth client_id must not be empty.');
      }

      // ! Resolve effective token-endpoint auth method
      $method = $authentication ?? ($secret !== null && $secret !== '' ? 'client_secret_basic' : 'none');
      if (in_array($method, self::AUTHENTICATION_METHODS, true) === false) {
         throw new InvalidArgumentException("Unsupported OAuth token_endpoint_auth_method: {$method}.");
      }
      if ($method !== 'none' && ($secret === null || $secret === '')) {
         throw new InvalidArgumentException("OAuth auth method '{$method}' requires a non-empty client_secret.");
      }

      $normalized = [];
      foreach ($redirects as $redirect) {
         if ($redirect === '') {
            throw new InvalidArgumentException('OAuth redirect URIs must be non-empty strings.');
         }

         $normalized[] = $redirect;
      }

      if ($issued !== null && $issued < 0) {
         throw new InvalidArgumentException('OAuth client_id_issued_at must not be negative.');
      }
      if ($expires !== null && $expires < 0) {
         throw new InvalidArgumentException('OAuth client_secret_expires_at must not be negative.');
      }

      // * Config
      $this->id = $id;
      $this->secret = $secret === '' ? null : $secret;
      $this->authentication = $method;
      $this->redirects = $normalized;
      $this->name = $name;
      $this->issued = $issued;
      $this->expires = $expires;
      $this->registrationToken = $registrationToken === '' ? null : $registrationToken;
      $this->registrationURI = $registrationURI === '' ? null : $registrationURI;
   }
}
