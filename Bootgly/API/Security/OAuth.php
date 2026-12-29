<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Security;


use const JSON_BIGINT_AS_STRING;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const PHP_INT_MAX;
use const PHP_QUERY_RFC3986;
use function array_is_list;
use function array_key_exists;
use function array_merge;
use function base64_encode;
use function explode;
use function hash_equals;
use function http_build_query;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function random_bytes;
use function rtrim;
use function str_contains;
use function str_starts_with;
use function strcasecmp;
use function strlen;
use function strpos;
use function strtolower;
use function strtr;
use function substr;
use function trim;
use function urldecode;
use function urlencode;
use Closure;
use InvalidArgumentException;
use JsonException;
use SensitiveParameter;
use Throwable;

use Bootgly\ABI\Clock;
use Bootgly\ABI\Data\URI;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ACI\Events\Abandonment;
use Bootgly\API\Security\OAuth\Authorization;
use Bootgly\API\Security\OAuth\Challenge;
use Bootgly\API\Security\OAuth\Client;
use Bootgly\API\Security\OAuth\Endpoint;
use Bootgly\API\Security\OAuth\Failure;
use Bootgly\API\Security\OAuth\Failure\Kinds;
use Bootgly\API\Security\OAuth\Grant;
use Bootgly\API\Security\OAuth\Metadata;
use Bootgly\API\Security\OAuth\Metadata\Resource;
use Bootgly\API\Security\OAuth\Metadata\Server;
use Bootgly\API\Security\OAuth\PKCE;
use Bootgly\API\Security\OAuth\Remote;
use Bootgly\API\Security\OAuth\Remote\Request;
use Bootgly\API\Security\OAuth\Remote\Response;
use Bootgly\API\Security\OAuth\Store;


/**
 * Transport-independent OAuth 2.1 client for API and MCP authorization flows.
 *
 * Implements:
 * - RFC 9728 Protected Resource Metadata discovery (`401` `WWW-Authenticate`
 *   `resource_metadata` first, then path-inserted and root well-known URIs,
 *   enforcing RFC 9728 §3.3 `resource` validation);
 * - RFC 8414 Authorization Server Metadata discovery (path-inserted well-known
 *   with OIDC Discovery fallback, enforcing RFC 8414 §3.3 exact `issuer`
 *   equality and mandatory PKCE `S256` support);
 * - RFC 7591 Dynamic Client Registration;
 * - OAuth 2.1 Authorization Code with mandatory PKCE (`S256` only), CSPRNG
 *   `state`, RFC 8707 `resource` indicators and RFC 9207 `iss` callback checks;
 * - Token refresh without assuming refresh-token rotation, evicting stale
 *   grants on `invalid_grant`;
 * - Step-up authorization on `403 insufficient_scope`;
 * - Strict RFC 8707 cross-resource isolation and a `bind()` closure hook that
 *   plugs directly into `Bootgly\WPI\Nodes\MCP_Client_CLI`'s `Token:` parameter.
 *
 * Tokens are never persisted by the client: they leave through the application's
 * `OAuth\Store` contract, and HTTP requests travel through an injected fetcher
 * (or `OAuth\Remote`'s hardened native fallback) so `API` never imports `WPI`.
 */
class OAuth
{
   use Redactable;


   /** Maximum configurable proactive refresh leeway (24 hours). */
   private const int MAX_LEEWAY = 86_400;
   /** RFC 6749 §3.3 `scope-token` grammar. */
   private const string SCOPE = '/^[\x21\x23-\x5B\x5D-\x7E]+$/D';
   /** RFC 6749 Appendix A visible ASCII (`1*VSCHAR`) for `code` and `state`. */
   private const string VSCHAR = '/^[\x20-\x7E]+$/D';
   /** Visible ASCII without spaces for Bearer `access_token`. */
   private const string ACCESS = '/^[\x21-\x7E]+$/D';

   // * Config
   /**
    * HTTP transport carrying discovery, registration and token requests.
    */
   public private(set) Remote $Remote;
   /**
    * Application-owned token store contract, or `null` when managing grants manually.
    */
   public private(set) null|Store $Store;
   /**
    * Wall clock used for grant issuance/expiry and proactive refresh leeway.
    */
   public private(set) Clock $Clock;
   /**
    * Proactive refresh window, in seconds, before an access token expires.
    */
   public int $leeway {
      set {
         if ($value < 0) {
            throw new InvalidArgumentException('OAuth refresh leeway must not be negative.');
         }
         if ($value > self::MAX_LEEWAY) {
            throw new InvalidArgumentException('OAuth refresh leeway is too large.');
         }

         $this->leeway = $value;
      }
   }
   /**
    * Whether `http://` OAuth endpoints and resource identifiers are permitted
    * (for local development and tests only; HTTPS is required by default).
    */
   public private(set) bool $insecure;


   /**
    * Create an OAuth 2.1 client.
    *
    * @param null|Store $Store Optional application-owned token store.
    * @param null|Remote $Remote Optional preconfigured HTTP transport seam.
    * @param null|callable $Fetcher Optional custom HTTP fetcher (`fn (Request): Response`).
    * @param null|Clock $Clock Injectable wall clock (defaults to system `Clock`).
    * @param int $leeway Proactive refresh leeway in seconds (default 30).
    * @param null|bool $insecure Allow `http://` URLs (`null` adopts `$Remote->insecure` or `false`).
    * @param null|bool $private Allow non-public IPs in the native fetcher (`null` adopts `$Remote->private` or `false`).
    *
    * @throws InvalidArgumentException When options contradict each other or are out of range.
    */
   public function __construct (
      null|Store $Store = null,
      null|Remote $Remote = null,
      #[SensitiveParameter] null|callable $Fetcher = null,
      null|Clock $Clock = null,
      int $leeway = 30,
      null|bool $insecure = null,
      null|bool $private = null
   )
   {
      // ? Contradictory transport configuration
      if ($Remote !== null && $Fetcher !== null) {
         throw new InvalidArgumentException('OAuth client accepts either Remote or Fetcher, not both.');
      }
      if ($Remote !== null && $insecure !== null && $insecure !== $Remote->insecure) {
         throw new InvalidArgumentException('OAuth client insecure setting must match the provided Remote instance.');
      }
      if ($Remote !== null && $private !== null && $private !== $Remote->private) {
         throw new InvalidArgumentException('OAuth client private setting must match the provided Remote instance.');
      }

      $allowInsecure = $Remote !== null ? $Remote->insecure : ($insecure ?? false);
      $allowPrivate = $Remote !== null ? $Remote->private : ($private ?? false);

      // * Config
      $this->Remote = $Remote ?? new Remote(
         Fetcher: $Fetcher,
         insecure: $allowInsecure,
         private: $allowPrivate
      );
      $this->Store = $Store;
      $this->Clock = $Clock ?? new Clock;
      $this->leeway = $leeway;
      $this->insecure = $allowInsecure;
   }

   /**
    * Discover both Protected Resource Metadata (RFC 9728) and Authorization
    * Server Metadata (RFC 8414) for `$resource`, starting from a `401`
    * `WWW-Authenticate` challenge when provided.
    *
    * @param string $resource Target protected resource URL (e.g. an MCP server endpoint).
    * @param null|Challenge|string $Challenge Optional `WWW-Authenticate` header or parsed `Challenge`.
    * @param null|string $issuer Optional preferred authorization server issuer (must appear in
    *        the protected resource's `authorization_servers`).
    *
    * @throws Failure `Discovery` or `Network` on validation or transport failure.
    */
   public function discover (
      #[SensitiveParameter] string $resource,
      #[SensitiveParameter] null|Challenge|string $Challenge = null,
      #[SensitiveParameter] null|string $issuer = null
   ): Metadata
   {
      // @ Step 1: RFC 9728 Protected Resource Metadata
      $Resource = $this->probe($resource, $Challenge);
      // ! Preserve public-origin taint across probe() -> describe() even under private: true
      $publicTainted = $this->Remote->public;

      // ! Select the authorization server issuer
      if ($issuer === null) {
         $selected = $Resource->servers[0];
      }
      else {
         if (in_array($issuer, $Resource->servers, true) === false) {
            throw new Failure(Kinds::Discovery, 'Requested issuer is not listed in protected resource authorization_servers.');
         }
         $selected = $issuer;
      }

      // @ Step 2: RFC 8414 Authorization Server Metadata (enforces issuer equality + S256)
      $Server = $this->load($selected, $publicTainted);

      // :
      return new Metadata($Resource, $Server);
   }

   /**
    * Discover RFC 9728 Protected Resource Metadata for `$resource`.
    *
    * Tries the `401` `WWW-Authenticate` `resource_metadata` URL first (when
    * present), then the path-inserted well-known URI and finally the root
    * well-known URI. A candidate that answers HTTP `200` with a JSON object and
    * fails RFC 9728 §3.3 validation fails discovery immediately without falling
    * through.
    *
    * @throws Failure `Discovery` or `Network`.
    */
   public function probe (
      #[SensitiveParameter] string $resource,
      #[SensitiveParameter] null|Challenge|string $Challenge = null
   ): Resource
   {
      // ! An https:// resource must never downgrade to http:// metadata or issuers even under insecure: true
      $allowHttp = $this->allow($resource);

      // ? Validate target resource URL
      try {
         Endpoint::validate($resource, $allowHttp, query: true);
         $wellKnown = Endpoint::discover($resource, $allowHttp);
      }
      catch (InvalidArgumentException $Exception) {
         throw new Failure(Kinds::Discovery, $Exception->getMessage(), Previous: $Exception);
      }

      // ! Build ordered, deduplicated discovery candidates
      $candidates = [];
      $seen = [];
      $publicTainted = false;

      if ($Challenge !== null) {
         $Parsed = is_string($Challenge) ? Challenge::parse($Challenge) : $Challenge;
         if ($Parsed === null) {
            throw new Failure(Kinds::Discovery, 'WWW-Authenticate header is not a valid Bearer challenge.');
         }
         if ($Parsed->metadata !== null) {
            try {
               Endpoint::validate($Parsed->metadata, $allowHttp, query: true);
            }
            catch (InvalidArgumentException) {
               throw new Failure(Kinds::Discovery, 'WWW-Authenticate resource_metadata is not a valid metadata URI.');
            }
            // ? Under private: true, a resource_metadata from a public, dual-stack, or unresolvable resource
            //   must never pivot discovery (even on the same hostname) onto a non-public IP
            if ($this->Remote->private) {
               $publicTainted = $this->Remote->check($resource);
            }
            $candidates[] = ['URI' => $Parsed->metadata, 'root' => false];
            $seen[$Parsed->metadata] = true;
         }
      }

      foreach ($wellKnown as $candidate) {
         if (isset($seen[$candidate['URI']])) {
            continue;
         }
         $seen[$candidate['URI']] = true;
         $candidates[] = $candidate;
      }

      $Last = null;
      // @@ Fetch candidates in order; only non-200 / non-JSON / non-policy failures fall through
      foreach ($candidates as $candidate) {
         try {
            $Response = $this->Remote->send(new Request(
               method: 'GET',
               URI: $candidate['URI'],
               headers: ['Accept' => 'application/json'],
               follow: true
            ), publicOnly: $publicTainted);
         }
         catch (Failure $Failure) {
            // ? Destination/SSRF/downgrade/size refusal fails discovery immediately
            if ($this->Remote->refused || $Failure->refusal) {
               throw $Failure;
            }
            $publicTainted = $publicTainted || $this->Remote->public;
            $Last = $Failure;

            continue;
         }
         $publicTainted = $publicTainted || $this->Remote->public;

         if ($Response->status !== 200) {
            $Last = new Failure(
               Kinds::Discovery,
               "Protected resource metadata endpoint returned HTTP {$Response->status}.",
               $Response->status
            );

            continue;
         }

         $decoded = self::decode($Response->body);
         if ($decoded === null) {
            $Last = new Failure(
               Kinds::Discovery,
               'Protected resource metadata response is not a valid JSON object.',
               $Response->status
            );

            continue;
         }

         // : RFC 9728 §3.3 — a JSON object that fails validation aborts discovery immediately
         return Resource::parse($decoded, $resource, $candidate['root'], $allowHttp);
      }

      throw $Last ?? new Failure(Kinds::Discovery, 'Protected resource metadata could not be discovered.');
   }

   /**
    * Discover RFC 8414 Authorization Server Metadata for `$issuer`.
    *
    * Tries the RFC 8414 §3 path-inserted well-known URI first, then OIDC
    * Discovery fallback URLs. A document that answers HTTP `200` with a JSON
    * object and fails RFC 8414 §3.3 `issuer` validation or omits PKCE `S256`
    * fails discovery immediately without falling through.
    *
    * @throws Failure `Discovery` or `Network`.
    */
   public function describe (#[SensitiveParameter] string $issuer): Server
   {
      // :
      return $this->load($issuer, false);
   }

   /**
    * Dynamically register an OAuth 2.1 client with the authorization server (RFC 7591).
    *
    * @param Metadata|Server $Metadata Verified authorization server metadata.
    * @param array<int,string> $redirects One or more redirect URIs (`https://` or loopback `http://`).
    * @param null|string $name Optional `client_name`.
    * @param null|string $authentication Preferred `token_endpoint_auth_method` (`none`,
    *        `client_secret_basic`, `client_secret_post`), or `null` to negotiate from metadata.
    * @param array<int,string> $scopes Optional requested scopes for registration metadata.
    * @param array<string,mixed> $extra Optional extra RFC 7591 metadata fields.
    *
    * @throws Failure `Registration` or `Network`.
    */
   public function register (
      Metadata|Server $Metadata,
      #[SensitiveParameter] array $redirects,
      null|string $name = null,
      null|string $authentication = null,
      array $scopes = [],
      #[SensitiveParameter] array $extra = []
   ): Client
   {
      // !
      $Server = $Metadata instanceof Metadata ? $Metadata->Server : $Metadata;
      if ($Server->registration === null) {
         throw new Failure(Kinds::Registration, 'Authorization server does not advertise a registration endpoint.');
      }

      // ? Re-validate issuer and registration endpoint (defends manually constructed Server objects)
      $allowHttp = $this->allow($Server->issuer);
      try {
         Endpoint::validate($Server->issuer, $allowHttp, query: false);
         Endpoint::validate($Server->registration, $allowHttp, query: true);
      }
      catch (InvalidArgumentException $Exception) {
         throw new Failure(Kinds::Registration, $Exception->getMessage(), Previous: $Exception);
      }

      // ? Validate redirect_uris
      if ($redirects === []) {
         throw new Failure(Kinds::Registration, 'Dynamic client registration requires at least one redirect URI.');
      }
      $validatedRedirects = [];
      foreach ($redirects as $redirect) {
         try {
            $validatedRedirects[] = Endpoint::redirect($redirect, $this->insecure);
         }
         catch (InvalidArgumentException $Exception) {
            throw new Failure(Kinds::Registration, $Exception->getMessage(), Previous: $Exception);
         }
      }

      // ! Negotiate token_endpoint_auth_method
      $method = $this->select($Server, $authentication);
      $cleanScopes = self::clean($scopes, Kinds::Registration);

      // ! Build RFC 7591 payload (core OAuth 2.1 fields always win over `$extra`)
      $grantTypes = ['authorization_code'];
      if (in_array('refresh_token', $Server->grantTypes, true)) {
         $grantTypes[] = 'refresh_token';
      }

      $payload = $extra;
      $payload['redirect_uris'] = $validatedRedirects;
      $payload['grant_types'] = $grantTypes;
      $payload['response_types'] = ['code'];
      $payload['token_endpoint_auth_method'] = $method;
      if ($name !== null && $name !== '') {
         $payload['client_name'] = $name;
      }
      if ($cleanScopes !== []) {
         $payload['scope'] = implode(' ', $cleanScopes);
      }

      // ! Encode without JSON_THROW_ON_ERROR so no JsonException frame captures `$extra`
      $JSON = json_encode($payload, JSON_UNESCAPED_SLASHES);
      if ($JSON === false) {
         throw new Failure(Kinds::Registration, 'Failed to encode dynamic client registration payload.');
      }

      // @ POST registration metadata (no redirects ever; enforce public-origin taint under private: true)
      $publicOnly = $Server->public || ($this->Remote->private && $this->Remote->check($Server->issuer));
      $Response = $this->Remote->send(new Request(
         method: 'POST',
         URI: $Server->registration,
         headers: [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
         ],
         body: $JSON,
         follow: false
      ), publicOnly: $publicOnly);

      if ($Response->status !== 201 && $Response->status !== 200) {
         [$error, $description] = self::diagnose($Response->body);
         $summary = $error !== null
            ? "Dynamic client registration failed ({$error})."
            : "Dynamic client registration returned HTTP {$Response->status}.";

         throw new Failure(Kinds::Registration, $summary, $Response->status, $error, $description);
      }

      $decoded = self::decode($Response->body);
      if ($decoded === null) {
         throw new Failure(Kinds::Registration, 'Dynamic client registration response is not a valid JSON object.', $Response->status);
      }

      // ? Parse client_id and credentials
      $clientId = $decoded['client_id'] ?? null;
      if (is_string($clientId) === false || $clientId === '') {
         throw new Failure(Kinds::Registration, 'Dynamic client registration response omitted client_id.', $Response->status);
      }

      $secret = $decoded['client_secret'] ?? null;
      if ($secret !== null && is_string($secret) === false) {
         throw new Failure(Kinds::Registration, 'Dynamic client registration client_secret must be a string.', $Response->status);
      }

      $effectiveMethod = $decoded['token_endpoint_auth_method'] ?? $method;
      if (is_string($effectiveMethod) === false || in_array($effectiveMethod, Client::AUTHENTICATION_METHODS, true) === false) {
         throw new Failure(Kinds::Registration, 'Dynamic client registration returned an unsupported token_endpoint_auth_method.', $Response->status);
      }
      if ($effectiveMethod !== 'none' && ($secret === null || $secret === '')) {
         throw new Failure(Kinds::Registration, "Dynamic client registration omitted client_secret for {$effectiveMethod}.", $Response->status);
      }

      $returnedRedirects = $validatedRedirects;
      if (array_key_exists('redirect_uris', $decoded)) {
         if (
            is_array($decoded['redirect_uris']) === false
            || $decoded['redirect_uris'] === []
            || array_is_list($decoded['redirect_uris']) === false
         ) {
            throw new Failure(Kinds::Registration, 'Dynamic client registration redirect_uris must be a non-empty list.', $Response->status);
         }
         $returnedRedirects = [];
         foreach ($decoded['redirect_uris'] as $entry) {
            if (is_string($entry) === false || $entry === '') {
               throw new Failure(Kinds::Registration, 'Dynamic client registration redirect_uris must contain non-empty strings.', $Response->status);
            }
            try {
               Endpoint::redirect($entry, $this->insecure);
            }
            catch (InvalidArgumentException) {
               throw new Failure(Kinds::Registration, 'Dynamic client registration returned an invalid redirect URI.', $Response->status);
            }
            if (in_array($entry, $validatedRedirects, true) === false) {
               throw new Failure(Kinds::Registration, 'Dynamic client registration returned an unrequested redirect URI.', $Response->status);
            }
            $returnedRedirects[] = $entry;
         }
      }

      $clientName = isset($decoded['client_name']) && is_string($decoded['client_name']) ? $decoded['client_name'] : $name;
      $issued = isset($decoded['client_id_issued_at']) && is_int($decoded['client_id_issued_at'])
         ? $decoded['client_id_issued_at']
         : null;
      $expires = isset($decoded['client_secret_expires_at']) && is_int($decoded['client_secret_expires_at'])
         ? $decoded['client_secret_expires_at']
         : null;
      $registrationToken = isset($decoded['registration_access_token']) && is_string($decoded['registration_access_token'])
         ? $decoded['registration_access_token']
         : null;
      $registrationURI = null;
      if (array_key_exists('registration_client_uri', $decoded) && $decoded['registration_client_uri'] !== null) {
         $rawRegistrationURI = $decoded['registration_client_uri'];
         if (is_string($rawRegistrationURI) === false || $rawRegistrationURI === '') {
            throw new Failure(Kinds::Registration, 'Dynamic client registration registration_client_uri must be a non-empty string.', $Response->status);
         }
         try {
            $registrationURI = Endpoint::validate($rawRegistrationURI, $allowHttp, query: true);
         }
         catch (InvalidArgumentException) {
            throw new Failure(Kinds::Registration, 'Dynamic client registration registration_client_uri is not a valid URI.', $Response->status);
         }
      }

      // :
      try {
         return new Client(
            id: $clientId,
            secret: $secret,
            authentication: $effectiveMethod,
            redirects: $returnedRedirects,
            name: $clientName,
            issued: $issued,
            expires: $expires,
            registrationToken: $registrationToken,
            registrationURI: $registrationURI
         );
      }
      catch (InvalidArgumentException $Exception) {
         throw new Failure(Kinds::Registration, $Exception->getMessage(), $Response->status, Previous: $Exception);
      }
   }

   /**
    * Build an OAuth 2.1 authorization-code request with mandatory PKCE (`S256`),
    * CSPRNG `state` and RFC 8707 `resource` indicator.
    *
    * @param Metadata|Server $Metadata Verified discovery metadata.
    * @param Client $Client Registered or configured OAuth client credentials.
    * @param string $redirect Redirect URI (`https://` or loopback `http://`).
    * @param string $resource Target protected resource identifier (RFC 8707).
    * @param array<int,string> $scopes Optional scopes to request.
    * @param null|PKCE $PKCE Optional PKCE `S256` pair (generated via CSPRNG when omitted).
    * @param null|string $state Optional CSRF `state` (>= 16 visible ASCII chars; generated via CSPRNG when omitted).
    *
    * @throws Failure `Authorization` or `Resource` when parameters violate OAuth 2.1 invariants.
    */
   public function authorize (
      Metadata|Server $Metadata,
      Client $Client,
      #[SensitiveParameter] string $redirect,
      #[SensitiveParameter] string $resource,
      array $scopes = [],
      null|PKCE $PKCE = null,
      #[SensitiveParameter] null|string $state = null
   ): Authorization
   {
      // !
      $Server = $Metadata instanceof Metadata ? $Metadata->Server : $Metadata;
      if (in_array(PKCE::METHOD, $Server->challengeMethods, true) === false) {
         throw new Failure(Kinds::Discovery, 'Authorization server does not advertise required PKCE S256 support.');
      }

      // ? Re-validate issuer and authorization endpoint (defends manually constructed Server objects)
      $allowHttp = $this->allow($Server->issuer);
      try {
         Endpoint::validate($Server->issuer, $allowHttp, query: false);
         Endpoint::validate($Server->authorization, $allowHttp, query: true);
      }
      catch (InvalidArgumentException $Exception) {
         throw new Failure(Kinds::Authorization, $Exception->getMessage(), Previous: $Exception);
      }
      if (Server::verify($Server->authorization) === false) {
         throw new Failure(Kinds::Authorization, 'Authorization endpoint must not contain reserved OAuth query parameters.');
      }

      // ? Validate redirect URI and check registration membership
      try {
         Endpoint::redirect($redirect, $this->insecure);
      }
      catch (InvalidArgumentException $Exception) {
         throw new Failure(Kinds::Authorization, $Exception->getMessage(), Previous: $Exception);
      }
      if ($Client->redirects !== [] && in_array($redirect, $Client->redirects, true) === false) {
         throw new Failure(Kinds::Authorization, 'Redirect URI is not registered for this OAuth client.');
      }

      // ? Canonicalize RFC 8707 resource and check Metadata\Resource binding when paired
      try {
         $canonical = Endpoint::normalize($resource, $this->insecure);
      }
      catch (InvalidArgumentException $Exception) {
         throw new Failure(Kinds::Resource, $Exception->getMessage(), Previous: $Exception);
      }
      if ($Metadata instanceof Metadata) {
         $advertised = $Metadata->Resource->resource;
         $matched = Endpoint::match($resource, $advertised, root: true, insecure: $this->insecure)
            || Endpoint::match($canonical, $advertised, root: true, insecure: $this->insecure);
         if ($matched === false) {
            try {
               $matched = Endpoint::normalize($advertised, $this->insecure) === $canonical;
            }
            catch (InvalidArgumentException) {
               $matched = false;
            }
         }
         if ($matched === false) {
            throw new Failure(Kinds::Resource, 'Authorization resource does not match the discovered protected resource metadata.');
         }
      }

      // ! PKCE S256 & CSPRNG state (>= 128 bits)
      $PKCE ??= PKCE::generate();
      if ($state === null) {
         $state = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
      }
      else if (strlen($state) < 16 || preg_match(self::VSCHAR, $state) !== 1) {
         throw new Failure(Kinds::Authorization, 'OAuth state parameter must be at least 16 visible ASCII characters.');
      }

      $cleanScopes = self::clean($scopes, Kinds::Authorization);

      // @ Compose authorization request URL
      $params = [
         'response_type' => 'code',
         'client_id' => $Client->id,
         'redirect_uri' => $redirect,
         'code_challenge' => $PKCE->challenge,
         'code_challenge_method' => PKCE::METHOD,
         'state' => $state,
         'resource' => $canonical,
      ];
      if ($cleanScopes !== []) {
         $params['scope'] = implode(' ', $cleanScopes);
      }

      $separator = str_contains($Server->authorization, '?') ? '&' : '?';
      $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
      $URI = "{$Server->authorization}{$separator}{$query}";

      // :
      return new Authorization(
         URI: $URI,
         state: $state,
         verifier: $PKCE->verifier,
         challenge: $PKCE->challenge,
         redirect: $redirect,
         resource: $canonical,
         issuer: $Server->issuer,
         issuerRequired: $Server->issuerResponse,
         scopes: $cleanScopes
      );
   }

   /**
    * Build a step-up authorization request from a `403` `WWW-Authenticate`
    * `insufficient_scope` challenge, merging existing granted scopes with the
    * newly required scopes and generating fresh PKCE `S256` and `state`.
    *
    * @param Challenge|string $Challenge `403` `WWW-Authenticate` header or parsed `Challenge`.
    * @param Metadata|Server $Metadata Verified discovery metadata.
    * @param Client $Client Registered or configured client credentials.
    * @param string $redirect Redirect URI.
    * @param string $resource Target protected resource identifier (RFC 8707).
    * @param null|Grant $Grant Optional current grant whose existing scopes should be preserved
    *        (falls back to `$this->Store` when omitted).
    * @param array<int,string> $scopes Optional additional scopes to request alongside the challenge's.
    *
    * @throws Failure `Scope`, `Resource` or `Authorization`.
    */
   public function upgrade (
      #[SensitiveParameter] Challenge|string $Challenge,
      Metadata|Server $Metadata,
      Client $Client,
      #[SensitiveParameter] string $redirect,
      #[SensitiveParameter] string $resource,
      null|Grant $Grant = null,
      array $scopes = []
   ): Authorization
   {
      // ? Parse and verify `insufficient_scope` challenge
      $Parsed = is_string($Challenge) ? Challenge::parse($Challenge) : $Challenge;
      if ($Parsed === null) {
         throw new Failure(Kinds::Scope, 'WWW-Authenticate header is not a valid Bearer challenge.');
      }
      if ($Parsed->insufficient === false) {
         throw new Failure(
            Kinds::Scope,
            'Step-up authorization requires an insufficient_scope Bearer challenge.',
            error: $Parsed->error,
            description: $Parsed->description
         );
      }

      $extraScopes = self::clean($scopes, Kinds::Scope);
      if ($Parsed->scopes === [] && $extraScopes === []) {
         throw new Failure(Kinds::Scope, 'Step-up challenge did not advertise required scopes.');
      }

      try {
         $canonical = Endpoint::normalize($resource, $this->insecure);
      }
      catch (InvalidArgumentException $Exception) {
         throw new Failure(Kinds::Resource, $Exception->getMessage(), Previous: $Exception);
      }

      // ! Preserve existing scopes already granted for THIS same resource only
      $existing = [];
      if ($Grant !== null) {
         if ($Grant->match($canonical, $this->insecure) === false) {
            throw new Failure(Kinds::Resource, 'Current OAuth grant is bound to a different resource.');
         }
         $existing = $Grant->scopes;
      }
      else if ($this->Store !== null) {
         $Stored = $this->fetch($canonical);
         if ($Stored !== null && $Stored->match($canonical, $this->insecure)) {
            $existing = $Stored->scopes;
         }
      }

      $merged = self::clean(array_merge($existing, $Parsed->scopes, $extraScopes), Kinds::Scope);

      // : Fresh PKCE S256 + fresh state + merged scopes + RFC 8707 resource
      return $this->authorize($Metadata, $Client, $redirect, $canonical, $merged);
   }

   /**
    * Validate an authorization callback (`state`, RFC 9207 `iss`, OAuth `error`,
    * duplicate parameters) and return the verified authorization `code`.
    *
    * @param Authorization $Authorization In-flight authorization request state.
    * @param array<string,mixed>|string $callback Callback query parameters, raw query string,
    *        or full callback URL.
    *
    * @throws Failure `Authorization` when validation fails or the server returned an error.
    */
   public function validate (Authorization $Authorization, #[SensitiveParameter] array|string $callback): string
   {
      // ! Unpack callback parameters strictly (refusing duplicates, fragments and type confusion)
      $params = self::unpack($callback, $Authorization->redirect);

      // ? Constant-time CSRF `state` verification FIRST (even on error callbacks)
      $state = $params['state'] ?? null;
      if (is_string($state) === false || $state === '' || hash_equals($Authorization->state, $state) === false) {
         throw new Failure(Kinds::Authorization, 'Authorization callback state mismatch.');
      }

      // ? RFC 9207 `iss` verification: required when advertised, and ALWAYS checked when present
      $iss = $params['iss'] ?? null;
      if ($Authorization->issuerRequired && (is_string($iss) === false || $iss === '')) {
         throw new Failure(Kinds::Authorization, 'Authorization callback omitted required iss parameter.');
      }
      if ($iss !== null && (is_string($iss) === false || $iss !== $Authorization->issuer)) {
         throw new Failure(Kinds::Authorization, 'Authorization callback issuer does not match the expected authorization server.');
      }

      // ? OAuth authorization error response
      $error = $params['error'] ?? null;
      if (is_string($error) && $error !== '') {
         $description = isset($params['error_description']) && is_string($params['error_description'])
            ? $params['error_description']
            : null;

         throw new Failure(
            Kinds::Authorization,
            "Authorization server refused authorization ({$error}).",
            error: $error,
            description: $description
         );
      }

      // ? Authorization code
      $code = $params['code'] ?? null;
      if (is_string($code) === false || $code === '' || preg_match(self::VSCHAR, $code) !== 1) {
         throw new Failure(Kinds::Authorization, 'Authorization callback omitted a valid authorization code.');
      }

      // :
      return $code;
   }

   /**
    * Validate the authorization callback and exchange the authorization code
    * with PKCE `code_verifier` and RFC 8707 `resource` for a bound `Grant`.
    *
    * When `$this->Store` is configured, the resulting grant is persisted via
    * `Store::save()`.
    *
    * @param Metadata|Server $Metadata Verified authorization server metadata.
    * @param Client $Client Registered or configured client credentials.
    * @param Authorization $Authorization In-flight authorization request state.
    * @param array<string,mixed>|string $callback Callback parameters, query string, or URL.
    *
    * @throws Failure `Authorization`, `Token`, `Network` or `Storage`.
    */
   public function exchange (
      Metadata|Server $Metadata,
      Client $Client,
      Authorization $Authorization,
      #[SensitiveParameter] array|string $callback
   ): Grant
   {
      // ? Verify metadata matches the in-flight authorization's issuer and endpoints are valid
      $Server = $Metadata instanceof Metadata ? $Metadata->Server : $Metadata;
      if ($Server->issuer !== $Authorization->issuer) {
         throw new Failure(Kinds::Authorization, 'Authorization server metadata issuer does not match the authorization request.');
      }
      $allowHttp = $this->allow($Server->issuer);
      try {
         Endpoint::validate($Server->issuer, $allowHttp, query: false);
         Endpoint::validate($Server->token, $allowHttp, query: true);
      }
      catch (InvalidArgumentException $Exception) {
         throw new Failure(Kinds::Token, $Exception->getMessage(), Previous: $Exception);
      }
      try {
         $canonical = Endpoint::normalize($Authorization->resource, $this->insecure);
      }
      catch (InvalidArgumentException $Exception) {
         throw new Failure(Kinds::Resource, $Exception->getMessage(), Previous: $Exception);
      }

      // @ Step 1: Verify callback (`state`, RFC 9207 `iss`, `error`, `code`)
      $code = $this->validate($Authorization, $callback);

      // ! Step 2: Compose token-exchange form request (RFC 6749 + PKCE + RFC 8707)
      $params = [
         'grant_type' => 'authorization_code',
         'code' => $code,
         'redirect_uri' => $Authorization->redirect,
         'code_verifier' => $Authorization->verifier,
         'resource' => $canonical,
      ];
      $headers = [
         'Content-Type' => 'application/x-www-form-urlencoded',
         'Accept' => 'application/json',
      ];
      self::authenticate($Client, $params, $headers);

      // ! Capture wall clock conservatively BEFORE the network round trip
      $issued = $this->Clock->time;

      // @ Step 3: POST to token endpoint (no redirects ever; enforce public-origin taint under private: true)
      $publicOnly = $Server->public || ($this->Remote->private && $this->Remote->check($Server->issuer));
      $Response = $this->Remote->send(new Request(
         method: 'POST',
         URI: $Server->token,
         headers: $headers,
         body: http_build_query($params, '', '&', PHP_QUERY_RFC3986),
         follow: false
      ), publicOnly: $publicOnly);

      if ($Response->status !== 200) {
         [$error, $description] = self::diagnose($Response->body);
         $summary = $error !== null
            ? "OAuth token exchange failed ({$error})."
            : "OAuth token endpoint returned HTTP {$Response->status}.";

         throw new Failure(Kinds::Token, $summary, $Response->status, $error, $description);
      }

      $Grant = self::issue(
         $Response,
         $canonical,
         $Server->issuer,
         $Authorization->scopes,
         $issued,
         null
      );

      // @ Persist through application store when configured
      if ($this->Store !== null) {
         $this->persist($Grant);
      }

      // :
      return $Grant;
   }

   /**
    * Refresh an existing `Grant` using its refresh token and RFC 8707 `resource`.
    *
    * Never assumes the server issues a new refresh token: when `refresh_token`
    * is omitted from the refresh response, the existing refresh token is
    * preserved; when present, it rotates to the new one. On `invalid_grant`,
    * any stored grant for the resource is evicted via `Store::forget()`.
    *
    * @param Metadata|Server $Metadata Verified authorization server metadata.
    * @param Client $Client Registered or configured client credentials.
    * @param Grant $Grant Existing grant carrying a refresh token.
    * @param null|array<int,string> $scopes Optional narrowed scope list for the refresh request.
    *
    * @throws Failure `Token`, `Resource`, `Network` or `Storage`.
    */
   public function refresh (
      Metadata|Server $Metadata,
      Client $Client,
      Grant $Grant,
      null|array $scopes = null
   ): Grant
   {
      // ? Refresh token and issuer match (never send a refresh token to another AS!)
      if ($Grant->refreshable === false || $Grant->refresh === null) {
         throw new Failure(Kinds::Token, 'OAuth grant does not carry a refresh token.');
      }

      $Server = $Metadata instanceof Metadata ? $Metadata->Server : $Metadata;
      if ($Server->issuer !== $Grant->issuer) {
         throw new Failure(Kinds::Token, 'OAuth grant issuer does not match the authorization server metadata.');
      }
      $allowHttp = $this->allow($Server->issuer);
      try {
         Endpoint::validate($Server->issuer, $allowHttp, query: false);
         Endpoint::validate($Server->token, $allowHttp, query: true);
      }
      catch (InvalidArgumentException $Exception) {
         throw new Failure(Kinds::Token, $Exception->getMessage(), Previous: $Exception);
      }

      try {
         $canonical = Endpoint::normalize($Grant->resource, $this->insecure);
      }
      catch (InvalidArgumentException $Exception) {
         throw new Failure(Kinds::Resource, $Exception->getMessage(), Previous: $Exception);
      }

      $requestedScopes = $scopes !== null ? self::clean($scopes, Kinds::Token) : [];

      // ! Build refresh request form body
      $params = [
         'grant_type' => 'refresh_token',
         'refresh_token' => $Grant->refresh,
         'resource' => $canonical,
      ];
      if ($requestedScopes !== []) {
         $params['scope'] = implode(' ', $requestedScopes);
      }
      $headers = [
         'Content-Type' => 'application/x-www-form-urlencoded',
         'Accept' => 'application/json',
      ];
      self::authenticate($Client, $params, $headers);

      // ! Capture wall clock conservatively BEFORE the network round trip
      $issued = $this->Clock->time;

      // @ POST to token endpoint (no redirects ever; enforce public-origin taint under private: true)
      $publicOnly = $Server->public || ($this->Remote->private && $this->Remote->check($Server->issuer));
      $Response = $this->Remote->send(new Request(
         method: 'POST',
         URI: $Server->token,
         headers: $headers,
         body: http_build_query($params, '', '&', PHP_QUERY_RFC3986),
         follow: false
      ), publicOnly: $publicOnly);

      if ($Response->status !== 200) {
         [$error, $description] = self::diagnose($Response->body);
         if ($error === 'invalid_grant' && $this->Store !== null) {
            $this->evict($canonical);
         }
         $summary = $error !== null
            ? "OAuth token refresh failed ({$error})."
            : "OAuth token endpoint returned HTTP {$Response->status}.";

         throw new Failure(Kinds::Token, $summary, $Response->status, $error, $description);
      }

      $defaultScopes = $requestedScopes !== [] ? $requestedScopes : $Grant->scopes;
      $Refreshed = self::issue(
         $Response,
         $canonical,
         $Server->issuer,
         $defaultScopes,
         $issued,
         $Grant->refresh
      );

      // @ Persist rotated/refreshed grant through application store
      if ($this->Store !== null) {
         $this->persist($Refreshed);
      }

      // :
      return $Refreshed;
   }

   /**
    * Resolve a Bearer access token for `$resource` from `$this->Store`,
    * enforcing strict RFC 8707 resource audience binding and proactively
    * refreshing within `$this->leeway` when `$Metadata` and `$Client` are given.
    *
    * Returns `null` when no grant is stored or the stored grant has expired and
    * cannot be refreshed. NEVER returns a token bound to another resource.
    *
    * @throws Failure `Storage`, `Resource`, `Token` or `Network`.
    */
   public function provide (
      #[SensitiveParameter] string $resource,
      null|Metadata|Server $Metadata = null,
      null|Client $Client = null,
      bool $force = false
   ): null|string
   {
      // ? Require an application store
      if ($this->Store === null) {
         throw new Failure(Kinds::Storage, 'OAuth token resolution requires a Store.');
      }

      try {
         $canonical = Endpoint::normalize($resource, $this->insecure);
      }
      catch (InvalidArgumentException $Exception) {
         throw new Failure(Kinds::Resource, $Exception->getMessage(), Previous: $Exception);
      }

      $Grant = $this->fetch($canonical);
      if ($Grant === null) {
         return null;
      }

      // ? Defense-in-depth RFC 8707 cross-resource isolation: NEVER send a token to another resource
      if ($Grant->match($canonical, $this->insecure) === false) {
         throw new Failure(Kinds::Resource, 'Stored OAuth grant is bound to a different resource.');
      }

      $now = $this->Clock->time;
      // ?: Fresh outside proactive refresh leeway
      if ($force === false && $Grant->check($now, $this->leeway)) {
         return $Grant->access;
      }

      // @ Refresh when refreshable and AS metadata + client credentials are supplied
      if ($Grant->refreshable && $Metadata !== null && $Client !== null) {
         return $this->refresh($Metadata, $Client, $Grant)->access;
      }

      // ?: Still valid right now (within leeway only) when refresh cannot run
      if ($force === false && $Grant->check($now, 0)) {
         return $Grant->access;
      }

      // : Expired and non-refreshable — send no token so caller can re-authorize
      return null;
   }

   /**
    * Produce a `fn (): null|string` Bearer token hook bound to `$resource`,
    * ready for `Bootgly\WPI\Nodes\MCP_Client_CLI`'s `Token:` parameter.
    *
    * @return Closure(): (null|string)
    *
    * @throws Failure `Storage` when no store is configured, or `Resource` when `$resource` is invalid.
    */
   public function bind (
      #[SensitiveParameter] string $resource,
      null|Metadata|Server $Metadata = null,
      null|Client $Client = null
   ): Closure
   {
      // ? Fail fast on missing store or invalid RFC 8707 resource URI
      if ($this->Store === null) {
         throw new Failure(Kinds::Storage, 'OAuth token hook binding requires a Store.');
      }
      try {
         $canonical = Endpoint::normalize($resource, $this->insecure);
      }
      catch (InvalidArgumentException $Exception) {
         throw new Failure(Kinds::Resource, $Exception->getMessage(), Previous: $Exception);
      }

      // :
      return fn (): null|string => $this->provide($canonical, $Metadata, $Client);
   }

   /**
    * Discover RFC 8414 Authorization Server Metadata for `$issuer`, carrying
    * public-origin taint from `discover()` when `$publicOnly` is true.
    *
    * @throws Failure `Discovery` or `Network`.
    */
   private function load (#[SensitiveParameter] string $issuer, bool $publicOnly): Server
   {
      // ! An https:// issuer must never downgrade to http:// endpoints even under insecure: true
      $allowHttp = $this->allow($issuer);

      // ? Validate issuer URI and derive well-known candidates
      try {
         $candidates = Endpoint::locate($issuer, $allowHttp);
      }
      catch (InvalidArgumentException $Exception) {
         throw new Failure(Kinds::Discovery, $Exception->getMessage(), Previous: $Exception);
      }

      $Last = null;
      $publicTainted = $publicOnly;
      // @@
      foreach ($candidates as $URL) {
         try {
            $Response = $this->Remote->send(new Request(
               method: 'GET',
               URI: $URL,
               headers: ['Accept' => 'application/json'],
               follow: true
            ), publicOnly: $publicTainted);
         }
         catch (Failure $Failure) {
            if ($this->Remote->refused || $Failure->refusal) {
               throw $Failure;
            }
            $publicTainted = $publicTainted || $this->Remote->public;
            $Last = $Failure;

            continue;
         }
         $publicTainted = $publicTainted || $this->Remote->public;

         if ($Response->status !== 200) {
            $Last = new Failure(
               Kinds::Discovery,
               "Authorization server metadata endpoint returned HTTP {$Response->status}.",
               $Response->status
            );

            continue;
         }

         $decoded = self::decode($Response->body);
         if ($decoded === null) {
            $Last = new Failure(
               Kinds::Discovery,
               'Authorization server metadata response is not a valid JSON object.',
               $Response->status
            );

            continue;
         }

         // : RFC 8414 §3.3 + mandatory PKCE S256 — invalid document aborts immediately; record public-origin taint
         return Server::parse($decoded, $issuer, $allowHttp, $publicTainted);
      }

      throw $Last ?? new Failure(Kinds::Discovery, 'Authorization server metadata could not be discovered.');
   }

   /**
    * Whether cleartext `http://` is permitted for URIs derived from `$base`:
    * only when `$this->insecure` is enabled AND `$base` itself uses `http://`
    * (an `https://` resource or issuer never downgrades to `http://`).
    */
   private function allow (#[SensitiveParameter] string $base): bool
   {
      return $this->insecure && str_starts_with(strtolower($base), 'http://');
   }

   /**
    * Negotiate a supported `token_endpoint_auth_method` for dynamic registration.
    *
    * @throws Failure `Registration` when requested or advertised methods are incompatible.
    */
   private function select (Server $Server, null|string $requested): string
   {
      // ?: Caller requested an explicit auth method
      if ($requested !== null) {
         if (in_array($requested, Client::AUTHENTICATION_METHODS, true) === false) {
            throw new Failure(Kinds::Registration, "Unsupported token_endpoint_auth_method: {$requested}.");
         }
         if (in_array($requested, $Server->authMethods, true) === false) {
            throw new Failure(Kinds::Registration, "Authorization server does not support {$requested}.");
         }

         return $requested;
      }

      // @@ Prefer public PKCE (`none`) first, then Basic, then Post
      foreach (Client::AUTHENTICATION_METHODS as $candidate) {
         if (in_array($candidate, $Server->authMethods, true)) {
            return $candidate;
         }
      }

      throw new Failure(Kinds::Registration, 'Authorization server supports no compatible token_endpoint_auth_method.');
   }

   /**
    * Load a grant from `$this->Store`, wrapping unexpected store throwables.
    *
    * @throws Failure `Storage` when the store throws.
    */
   private function fetch (#[SensitiveParameter] string $resource): null|Grant
   {
      if ($this->Store === null) {
         return null;
      }

      try {
         return $this->Store->load($resource);
      }
      catch (Abandonment $Abandonment) {
         throw $Abandonment;
      }
      catch (Failure $Failure) {
         throw $Failure;
      }
      catch (Throwable $Throwable) {
         throw new Failure(Kinds::Storage, "OAuth store load failed: {$Throwable->getMessage()}", Previous: $Throwable);
      }
   }

   /**
    * Save a grant through `$this->Store`, wrapping unexpected store throwables.
    *
    * @throws Failure `Storage` when the store throws.
    */
   private function persist (Grant $Grant): void
   {
      if ($this->Store === null) {
         return;
      }

      try {
         $this->Store->save($Grant);
      }
      catch (Abandonment $Abandonment) {
         throw $Abandonment;
      }
      catch (Failure $Failure) {
         throw $Failure;
      }
      catch (Throwable $Throwable) {
         throw new Failure(Kinds::Storage, "OAuth store save failed: {$Throwable->getMessage()}", Previous: $Throwable);
      }
   }

   /**
    * Forget a grant through `$this->Store`, wrapping unexpected store throwables.
    *
    * @throws Failure `Storage` when the store throws.
    */
   private function evict (#[SensitiveParameter] string $resource): void
   {
      if ($this->Store === null) {
         return;
      }

      try {
         $this->Store->forget($resource);
      }
      catch (Abandonment $Abandonment) {
         throw $Abandonment;
      }
      catch (Failure $Failure) {
         throw $Failure;
      }
      catch (Throwable $Throwable) {
         throw new Failure(Kinds::Storage, "OAuth store forget failed: {$Throwable->getMessage()}", Previous: $Throwable);
      }
   }

   /**
    * Apply client authentication to a token endpoint request per RFC 6749 §2.3.
    *
    * @param array<string,string> $params
    * @param array<string,string> $headers
    */
   private static function authenticate (Client $Client, #[SensitiveParameter] array &$params, #[SensitiveParameter] array &$headers): void
   {
      // @
      if ($Client->authentication === 'client_secret_basic') {
         // ! RFC 6749 §2.3.1: x-www-form-urlencoded client_id and client_secret before Basic Base64
         $encodedId = urlencode($Client->id);
         $encodedSecret = urlencode((string) $Client->secret);
         $encoded = base64_encode("{$encodedId}:{$encodedSecret}");
         $headers['Authorization'] = "Basic {$encoded}";

         return;
      }

      if ($Client->authentication === 'client_secret_post') {
         $params['client_id'] = $Client->id;
         $params['client_secret'] = (string) $Client->secret;

         return;
      }

      // ! Public client (`none`): client_id in body, no secret, no Authorization header
      $params['client_id'] = $Client->id;
   }

   /**
    * Parse and validate a `200` OAuth token response into a bound `Grant`.
    *
    * @param list<string> $defaultScopes
    *
    * @throws Failure `Token` when the response body or token fields are invalid.
    */
   private static function issue (
      Response $Response,
      #[SensitiveParameter] string $resource,
      #[SensitiveParameter] string $issuer,
      array $defaultScopes,
      int $issued,
      #[SensitiveParameter] null|string $fallbackRefresh
   ): Grant
   {
      // ? Decode JSON object
      $decoded = self::decode($Response->body);
      if ($decoded === null) {
         throw new Failure(Kinds::Token, 'OAuth token response is not a valid JSON object.', $Response->status);
      }

      // ? Require Bearer token_type (case-insensitive)
      $tokenType = $decoded['token_type'] ?? null;
      if (is_string($tokenType) === false || strcasecmp($tokenType, 'Bearer') !== 0) {
         throw new Failure(Kinds::Token, 'OAuth token response must specify token_type Bearer.', $Response->status);
      }

      // ? Require non-empty visible ASCII access_token
      $access = $decoded['access_token'] ?? null;
      if (is_string($access) === false || $access === '' || preg_match(self::ACCESS, $access) !== 1) {
         throw new Failure(Kinds::Token, 'OAuth token response omitted a valid access_token.', $Response->status);
      }

      // ! Optional expires_in (non-negative integer seconds without Unix-timestamp overflow)
      $expires = null;
      if (isset($decoded['expires_in'])) {
         $rawExpires = $decoded['expires_in'];
         if (is_int($rawExpires) === false || $rawExpires < 0 || $rawExpires > PHP_INT_MAX - $issued) {
            throw new Failure(Kinds::Token, 'OAuth token response expires_in must be a valid non-negative integer.', $Response->status);
         }
         $expires = $issued + $rawExpires;
      }

      // ! Optional refresh_token — rotate when issued, preserve fallback when omitted
      $refresh = $fallbackRefresh;
      if (isset($decoded['refresh_token'])) {
         $rawRefresh = $decoded['refresh_token'];
         if (is_string($rawRefresh) === false || $rawRefresh === '' || preg_match(self::VSCHAR, $rawRefresh) !== 1) {
            throw new Failure(Kinds::Token, 'OAuth token response refresh_token is invalid.', $Response->status);
         }
         $refresh = $rawRefresh;
      }

      // ! Optional scope (space-delimited; defaults to requested/prior scopes when omitted)
      $scopes = $defaultScopes;
      if (isset($decoded['scope'])) {
         $rawScope = $decoded['scope'];
         if (is_string($rawScope) === false) {
            throw new Failure(Kinds::Token, 'OAuth token response scope must be a string.', $Response->status);
         }
         $scopes = $rawScope === '' ? [] : self::clean(explode(' ', $rawScope), Kinds::Token);
      }

      // :
      try {
         return new Grant(
            access: $access,
            refresh: $refresh,
            resource: $resource,
            issuer: $issuer,
            scopes: $scopes,
            issued: $issued,
            expires: $expires,
            type: 'Bearer'
         );
      }
      catch (InvalidArgumentException $Exception) {
         throw new Failure(Kinds::Token, $Exception->getMessage(), $Response->status, Previous: $Exception);
      }
   }

   /**
    * Unpack authorization callback parameters strictly, rejecting fragments,
    * redirect URL mismatches, control characters and duplicate keys.
    *
    * @param array<string,mixed>|string $callback
    *
    * @return array<string,mixed>
    *
    * @throws Failure `Authorization` when the callback is malformed or polluted.
    */
   private static function unpack (#[SensitiveParameter] array|string $callback, #[SensitiveParameter] string $expectedRedirect): array
   {
      $ParsedExpected = URI::parse($expectedRedirect);
      if ($ParsedExpected === null) {
         throw new Failure(Kinds::Authorization, 'Expected redirect URI is invalid.');
      }
      $expectedStaticQuery = $ParsedExpected->query;

      // ?: Already an associative parameter map
      if (is_array($callback)) {
         $params = $callback;
      }
      else {
         // ? Reject fragments and control characters
         if (str_contains($callback, '#') || preg_match('/[\x00-\x1F\x7F]/', $callback) === 1) {
            throw new Failure(Kinds::Authorization, 'Authorization callback URI contains forbidden characters.');
         }

         // ! Full callback URL (strictly scheme-prefixed): verify origin, path and query
         if (preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:\/\//', $callback) === 1) {
            $ParsedCallback = URI::parse($callback);
            if ($ParsedCallback === null) {
               throw new Failure(Kinds::Authorization, 'Authorization callback URL is invalid.');
            }
            $callbackPort = $ParsedCallback->port ?? ($ParsedCallback->scheme === 'https' ? 443 : 80);
            $expectedPort = $ParsedExpected->port ?? ($ParsedExpected->scheme === 'https' ? 443 : 80);
            $callbackPath = $ParsedCallback->path === '' ? '/' : $ParsedCallback->path;
            $expectedPath = $ParsedExpected->path === '' ? '/' : $ParsedExpected->path;
            if (
               $ParsedCallback->scheme !== $ParsedExpected->scheme
               || $ParsedCallback->hostname !== $ParsedExpected->hostname
               || $callbackPort !== $expectedPort
               || $callbackPath !== $expectedPath
               || $ParsedCallback->userinfo !== null
            ) {
               throw new Failure(Kinds::Authorization, 'Authorization callback URL does not match the expected redirect URI.');
            }
            $query = $ParsedCallback->query ?? '';
            if (str_starts_with($query, '?')) {
               throw new Failure(Kinds::Authorization, 'Authorization callback query string is malformed.');
            }
         }
         else {
            // ? Refuse protocol-relative (`//evil/...`) and relative-path (`/wrong/path?...`) callbacks
            if (str_starts_with($callback, '/')) {
               throw new Failure(Kinds::Authorization, 'Authorization callback URL does not match the expected redirect URI.');
            }
            if (str_starts_with($callback, '?')) {
               $query = substr($callback, 1);
               if (str_starts_with($query, '?')) {
                  throw new Failure(Kinds::Authorization, 'Authorization callback query string is malformed.');
               }
            }
            else {
               $question = strpos($callback, '?');
               $equals = strpos($callback, '=');
               if ($question !== false && ($equals === false || $question < $equals)) {
                  throw new Failure(Kinds::Authorization, 'Authorization callback URL does not match the expected redirect URI.');
               }
               $amp = strpos($callback, '&');
               $firstPair = $amp === false ? $callback : substr($callback, 0, $amp);
               $firstEq = strpos($firstPair, '=');
               $firstKey = $firstEq === false ? $firstPair : substr($firstPair, 0, $firstEq);
               if (str_contains($firstKey, '/') || str_contains($firstKey, ':')) {
                  throw new Failure(Kinds::Authorization, 'Authorization callback URL does not match the expected redirect URI.');
               }
               $query = $callback;
            }
         }

         $params = self::split($query);
      }

      // ? Enforce static query parameters from `$expectedRedirect` across full-URL, raw-query, and array callbacks
      if ($expectedStaticQuery !== null && $expectedStaticQuery !== '') {
         foreach (self::split($expectedStaticQuery) as $expectedKey => $expectedValue) {
            if (array_key_exists($expectedKey, $params) === false || $params[$expectedKey] !== $expectedValue) {
               throw new Failure(Kinds::Authorization, 'Authorization callback URL does not match the expected redirect URI query parameters.');
            }
         }
      }

      // :
      return $params;
   }

   /**
    * Split a raw query string into key/value pairs, refusing duplicate parameter names.
    *
    * @return array<string,string>
    *
    * @throws Failure `Authorization` on duplicate keys.
    */
   private static function split (#[SensitiveParameter] string $query): array
   {
      if ($query === '') {
         return [];
      }

      $params = [];
      // @@ Parse `key=value` pairs strictly, rejecting duplicate parameter names
      foreach (explode('&', $query) as $pair) {
         if ($pair === '') {
            continue;
         }
         $equals = strpos($pair, '=');
         $key = $equals === false ? urldecode($pair) : urldecode(substr($pair, 0, $equals));
         $value = $equals === false ? '' : urldecode(substr($pair, $equals + 1));

         if (isset($params[$key])) {
            throw new Failure(Kinds::Authorization, 'Authorization callback contains duplicate parameters.');
         }
         $params[$key] = $value;
      }

      // :
      return $params;
   }

   /**
    * Validate and deduplicate a list of RFC 6749 §3.3 scope tokens.
    *
    * @param array<int,mixed> $scopes
    *
    * @return list<string>
    *
    * @throws Failure When any scope entry is invalid.
    */
   private static function clean (array $scopes, Kinds $kind): array
   {
      // !
      $normalized = [];
      $seen = [];

      // @@
      foreach ($scopes as $scope) {
         if (is_string($scope) === false || $scope === '' || preg_match(self::SCOPE, $scope) !== 1) {
            throw new Failure($kind, 'OAuth scope contains invalid characters.');
         }
         if (isset($seen[$scope]) === false) {
            $seen[$scope] = true;
            $normalized[] = $scope;
         }
      }

      // :
      return $normalized;
   }

   /**
    * Decode a JSON object safely (`null` for invalid JSON or non-object top-level values such as `[]`).
    *
    * @return null|array<string,mixed>
    */
   private static function decode (#[SensitiveParameter] string $body): null|array
   {
      // ? Fast-fail non-object JSON (including empty JSON array `[]`)
      $trimmed = trim($body);
      if ($trimmed === '' || $trimmed[0] !== '{') {
         return null;
      }

      try {
         $decoded = json_decode($trimmed, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
      }
      catch (JsonException) {
         return null;
      }

      if (is_array($decoded) === false) {
         return null;
      }

      /** @var array<string,mixed> $decoded */
      return $decoded;
   }

   /**
    * Extract standard OAuth `error` and `error_description` fields from an error JSON body.
    *
    * @return array{0:null|string,1:null|string}
    */
   private static function diagnose (#[SensitiveParameter] string $body): array
   {
      $decoded = self::decode($body);
      if ($decoded === null) {
         return [null, null];
      }

      $error = isset($decoded['error']) && is_string($decoded['error']) && $decoded['error'] !== ''
         ? $decoded['error']
         : null;
      $description = isset($decoded['error_description']) && is_string($decoded['error_description']) && $decoded['error_description'] !== ''
         ? $decoded['error_description']
         : null;

      return [$error, $description];
   }
}
