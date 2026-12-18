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
use function preg_match;
use function strcasecmp;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;


/**
 * Issued OAuth 2.1 Bearer token grant, bound strictly to its canonical RFC 8707
 * protected-resource identifier and authorization server issuer.
 *
 * Applications persist and hydrate this snapshot through their `OAuth\Store`
 * implementation; the OAuth client never persists tokens itself. `$access` and
 * `$refresh` are marked `#[Secret]` and never reach debug dumps or traces.
 */
final class Grant
{
   use Redactable;


   /** Visible ASCII without spaces/controls (safe for `Authorization: Bearer`). */
   private const string ACCESS = '/^[\x21-\x7E]+$/D';
   /** RFC 6749 Appendix A `refresh_token` (`1*VSCHAR`). */
   private const string REFRESH = '/^[\x20-\x7E]+$/D';

   // * Config
   /**
    * OAuth 2.1 Bearer access token.
    */
   #[Secret]
   public private(set) string $access;
   /**
    * Optional OAuth 2.1 refresh token (`null` when the server did not issue one).
    */
   #[Secret]
   public private(set) null|string $refresh;
   /**
    * Token type — always `Bearer`.
    */
   public private(set) string $type;
   /**
    * Canonical RFC 8707 protected-resource identifier this grant is bound to.
    */
   public private(set) string $resource;
   /**
    * Authorization server issuer identifier that issued this grant.
    */
   public private(set) string $issuer;
   /**
    * Granted scopes, deduplicated in order.
    *
    * @var list<string>
    */
   public private(set) array $scopes;
   /**
    * Wall-clock Unix timestamp when this grant was issued/received.
    */
   public private(set) int $issued;
   /**
    * Wall-clock Unix timestamp when `$access` expires, or `null` when omitted by the server.
    */
   public private(set) null|int $expires;

   // * Metadata
   /**
    * Whether this grant carries a refresh token.
    */
   public bool $refreshable {
      get => $this->refresh !== null && $this->refresh !== '';
   }


   /**
    * Create an issued OAuth 2.1 Bearer token grant snapshot.
    *
    * @param string $access Bearer access token.
    * @param null|string $refresh Optional refresh token (`null` when not issued).
    * @param string $resource Canonical RFC 8707 target resource identifier.
    * @param string $issuer Authorization server issuer URI.
    * @param array<int,string> $scopes Granted scopes.
    * @param int $issued Unix timestamp when issued.
    * @param null|int $expires Unix timestamp when access token expires (`null` if unknown).
    * @param string $type Token type (must be `Bearer`, case-insensitive).
    *
    * @throws InvalidArgumentException When any token or binding field is invalid.
    */
   public function __construct (
      #[SensitiveParameter] string $access,
      #[SensitiveParameter] null|string $refresh,
      #[SensitiveParameter] string $resource,
      #[SensitiveParameter] string $issuer,
      array $scopes = [],
      int $issued = 0,
      null|int $expires = null,
      string $type = 'Bearer'
   )
   {
      // ? Access token syntax (safe in HTTP Authorization header)
      if ($access === '' || preg_match(self::ACCESS, $access) !== 1) {
         throw new InvalidArgumentException('OAuth access token must be non-empty visible ASCII.');
      }
      if ($refresh !== null && $refresh !== '' && preg_match(self::REFRESH, $refresh) !== 1) {
         throw new InvalidArgumentException('OAuth refresh token contains invalid characters.');
      }
      if (strcasecmp($type, 'Bearer') !== 0) {
         throw new InvalidArgumentException('OAuth 2.1 client supports Bearer tokens only.');
      }
      if ($resource === '') {
         throw new InvalidArgumentException('OAuth grant resource identifier must not be empty.');
      }
      if ($issuer === '') {
         throw new InvalidArgumentException('OAuth grant issuer identifier must not be empty.');
      }
      if ($issued < 0) {
         throw new InvalidArgumentException('OAuth grant issued timestamp must not be negative.');
      }
      if ($expires !== null && $expires < 0) {
         throw new InvalidArgumentException('OAuth grant expiry timestamp must not be negative.');
      }

      $normalized = [];
      $seen = [];
      foreach ($scopes as $scope) {
         if ($scope === '') {
            throw new InvalidArgumentException('OAuth grant scopes must be non-empty strings.');
         }
         if (isset($seen[$scope]) === false) {
            $seen[$scope] = true;
            $normalized[] = $scope;
         }
      }

      // * Config
      $this->access = $access;
      $this->refresh = $refresh === '' ? null : $refresh;
      $this->type = 'Bearer';
      $this->resource = $resource;
      $this->issuer = $issuer;
      $this->scopes = $normalized;
      $this->issued = $issued;
      $this->expires = $expires;
   }

   /**
    * Check whether the access token is still fresh at `$now` (with `$leeway` seconds of safety margin).
    */
   public function check (int $now, int $leeway = 0): bool
   {
      // ?: No expiry advertised by the server
      if ($this->expires === null) {
         return true;
      }

      $margin = $leeway < 0 ? 0 : $leeway;

      // :
      return $this->expires > ($now + $margin);
   }

   /**
    * Check whether this grant is strictly bound to `$resource` (RFC 8707 canonical match).
    */
   public function match (#[SensitiveParameter] string $resource, bool $insecure = false): bool
   {
      // !
      try {
         $bound = Endpoint::normalize($this->resource, $insecure);
         $target = Endpoint::normalize($resource, $insecure);
      }
      catch (InvalidArgumentException) {
         return false;
      }

      // :
      return $bound === $target;
   }

   /**
    * Check whether this grant includes every required scope.
    */
   public function cover (string ...$scopes): bool
   {
      // @@
      foreach ($scopes as $scope) {
         if (in_array($scope, $this->scopes, true) === false) {
            return false;
         }
      }

      // :
      return true;
   }
}
