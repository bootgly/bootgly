<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Security\OAuth\Tests;


use const PHP_INT_MAX;
use function assert;
use function base64_encode;
use function json_decode;
use function json_encode;
use function parse_str;
use function str_contains;
use function urlencode;
use InvalidArgumentException;

use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Security\OAuth;
use Bootgly\API\Security\OAuth\Authorization;
use Bootgly\API\Security\OAuth\Client;
use Bootgly\API\Security\OAuth\Failure;
use Bootgly\API\Security\OAuth\Failure\Kinds;
use Bootgly\API\Security\OAuth\Grant;
use Bootgly\API\Security\OAuth\Metadata\Server;
use Bootgly\API\Security\OAuth\Remote;
use Bootgly\API\Security\OAuth\Remote\Request;
use Bootgly\API\Security\OAuth\Remote\Response;
use Bootgly\API\Security\OAuth\Stores\Memory;


return new Test(
   description: 'RFC 7591 dynamic registration, auth-code exchange, RFC 6749 §2.3.1 client auth, refresh preservation & rotation, and invalid_grant eviction',
   test: function () {
      $Server = new Server(
         issuer: 'https://as.example.com',
         authorization: 'https://as.example.com/authorize',
         token: 'https://as.example.com/token',
         registration: 'https://as.example.com/register',
         authMethods: ['none', 'client_secret_basic', 'client_secret_post'],
         grantTypes: ['authorization_code', 'refresh_token'],
         issuerResponse: true
      );
      $Clock = new Clock(1_700_000_000);
      $Store = new Memory;

      /** @var list<Request> $Requests */
      $Requests = [];
      $step = 0;

      $OAuth = new OAuth(
         Store: $Store,
         Fetcher: static function (Request $Request) use (&$Requests, &$step): Response {
            $Requests[] = $Request;
            $step++;

            if ($Request->URI === 'https://as.example.com/register') {
               $body = json_decode((string) $Request->body, true);
               $method = $body['token_endpoint_auth_method'] ?? 'none';

               return match ($method) {
                  'none' => new Response(201, (string) json_encode([
                     'client_id' => 'pub-client-1',
                     'redirect_uris' => $body['redirect_uris'],
                     'token_endpoint_auth_method' => 'none',
                     'client_name' => $body['client_name'] ?? null,
                     'client_id_issued_at' => 1_700_000_000,
                  ])),
                  default => new Response(201, (string) json_encode([
                     'client_id' => 'conf+id/1',
                     'client_secret' => 'sec+ret=1/2',
                     'redirect_uris' => $body['redirect_uris'],
                     'token_endpoint_auth_method' => $method,
                     'client_secret_expires_at' => 0,
                  ])),
               };
            }

            // Token endpoint responses keyed by step
            return match ($step) {
               // #3: authorization_code exchange (returns access + refresh_token)
               3 => new Response(200, (string) json_encode([
                  'access_token' => 'access-v1',
                  'token_type' => 'bearer',
                  'expires_in' => 100,
                  'refresh_token' => 'refresh-v1',
                  'scope' => 'tools:read',
               ])),
               // #4: refresh WITHOUT rotated refresh_token (MUST preserve refresh-v1!)
               4 => new Response(200, (string) json_encode([
                  'access_token' => 'access-v2',
                  'token_type' => 'Bearer',
                  'expires_in' => 100,
               ])),
               // #5: refresh WITH rotated refresh_token (MUST rotate to refresh-v2!)
               5 => new Response(200, (string) json_encode([
                  'access_token' => 'access-v3',
                  'token_type' => 'Bearer',
                  'expires_in' => 100,
                  'refresh_token' => 'refresh-v2',
                  'scope' => 'tools:read tools:write',
               ])),
               // #6: refresh returning invalid_grant (MUST evict from Store!)
               6 => new Response(400, (string) json_encode([
                  'error' => 'invalid_grant',
                  'error_description' => 'Refresh token was revoked',
               ])),
               default => new Response(500, ''),
            };
         },
         Clock: $Clock,
         leeway: 30
      );

      // @ 1. Dynamic registration: public client (`none`) and confidential (`client_secret_basic`)
      $PublicClient = $OAuth->register(
         Metadata: $Server,
         redirects: ['http://127.0.0.1:8765/cb'],
         name: 'Bootgly CLI'
      );
      $ConfidentialClient = $OAuth->register(
         Metadata: $Server,
         redirects: ['https://app.example.com/cb'],
         name: 'Bootgly Web',
         authentication: 'client_secret_basic'
      );
      yield assert(
         assertion: $PublicClient->id === 'pub-client-1'
            && $PublicClient->secret === null
            && $PublicClient->confidential === false
            && $PublicClient->authentication === 'none'
            && $ConfidentialClient->id === 'conf+id/1'
            && $ConfidentialClient->secret === 'sec+ret=1/2'
            && $ConfidentialClient->confidential === true
            && $ConfidentialClient->authentication === 'client_secret_basic'
            && $Requests[0]->follow === false
            && $Requests[1]->follow === false,
         description: 'Registers public and confidential OAuth 2.1 clients via RFC 7591 without following redirects'
      );

      // @ 2. Authorization code exchange with RFC 6749 §2.3.1 Basic encoding, PKCE code_verifier & RFC 8707 resource
      $Authorization = $OAuth->authorize(
         Metadata: $Server,
         Client: $ConfidentialClient,
         redirect: 'https://app.example.com/cb',
         resource: 'https://rs.example.com/mcp',
         scopes: ['tools:read']
      );
      $Grant1 = $OAuth->exchange($Server, $ConfidentialClient, $Authorization, [
         'code' => 'code-xyz',
         'state' => $Authorization->state,
         'iss' => 'https://as.example.com',
      ]);

      $exchangeRequest = $Requests[2];
      $exchangeForm = [];
      parse_str((string) $exchangeRequest->body, $exchangeForm);
      $expectedBasic = 'Basic ' . base64_encode(urlencode('conf+id/1') . ':' . urlencode('sec+ret=1/2'));
      yield assert(
         assertion: $Grant1->access === 'access-v1'
            && $Grant1->refresh === 'refresh-v1'
            && $Grant1->type === 'Bearer'
            && $Grant1->resource === 'https://rs.example.com/mcp'
            && $Grant1->issuer === 'https://as.example.com'
            && $Grant1->issued === 1_700_000_000
            && $Grant1->expires === 1_700_000_100
            && $Grant1->scopes === ['tools:read']
            && ($exchangeRequest->headers['Authorization'] ?? '') === $expectedBasic
            && $exchangeRequest->follow === false
            && ($exchangeForm['grant_type'] ?? '') === 'authorization_code'
            && ($exchangeForm['code'] ?? '') === 'code-xyz'
            && ($exchangeForm['code_verifier'] ?? '') === $Authorization->verifier
            && ($exchangeForm['resource'] ?? '') === 'https://rs.example.com/mcp'
            && isset($exchangeForm['client_secret']) === false
            && $Store->load('https://rs.example.com/mcp')?->access === 'access-v1',
         description: 'Exchanges authorization code with PKCE, RFC 8707 resource, RFC 6749 §2.3.1 Basic auth and saves grant to Store'
      );

      // @ 3. Proactive refresh via Fake\Clock inside leeway — response OMITS refresh_token, MUST preserve refresh-v1!
      $Clock->advance(69); // 31s left (> 30s leeway): still fresh, no network call
      $tokenBeforeLeeway = $OAuth->provide('https://rs.example.com/mcp', $Server, $ConfidentialClient);
      $Clock->advance(1);  // 30s left (<= 30s leeway): triggers proactive refresh!
      $tokenAfterRefresh1 = $OAuth->provide('https://rs.example.com/mcp', $Server, $ConfidentialClient);
      $Stored2 = $Store->load('https://rs.example.com/mcp');
      yield assert(
         assertion: $tokenBeforeLeeway === 'access-v1'
            && $tokenAfterRefresh1 === 'access-v2'
            && $Stored2 !== null
            && $Stored2->refresh === 'refresh-v1'
            && $Stored2->scopes === ['tools:read']
            && $Stored2->expires === 1_700_000_170,
         description: 'Proactively refreshes within leeway and preserves existing refresh_token when server omits it'
      );

      // @ 4. Refresh WITH rotated refresh_token rotates to refresh-v2 and updates Store
      $Clock->advance(80);
      $Grant3 = $OAuth->refresh($Server, $ConfidentialClient, $Stored2);
      yield assert(
         assertion: $Grant3->access === 'access-v3'
            && $Grant3->refresh === 'refresh-v2'
            && $Grant3->scopes === ['tools:read', 'tools:write']
            && $Store->load('https://rs.example.com/mcp')?->refresh === 'refresh-v2',
         description: 'Rotates refresh_token and persists updated Grant when server returns a new refresh_token'
      );

      // @ 5. Refresh invalid_grant evicts stale grant from Store and throws typed Failure
      $invalidGrantFailure = null;
      try {
         $OAuth->refresh($Server, $ConfidentialClient, $Grant3);
      }
      catch (Failure $Failure) {
         $invalidGrantFailure = $Failure;
      }
      yield assert(
         assertion: $invalidGrantFailure !== null
            && $invalidGrantFailure->kind === Kinds::Token
            && $invalidGrantFailure->status === 400
            && $invalidGrantFailure->error === 'invalid_grant'
            && $Store->load('https://rs.example.com/mcp') === null,
         description: 'Evicts stale grant from Store on invalid_grant refresh failure'
      );

      // @ 6. Refuses non-Bearer token_type, missing refresh_token on refresh, and issuer mismatch on refresh
      $NonBearerOAuth = new OAuth(Fetcher: static fn (): Response => new Response(200, (string) json_encode([
         'access_token' => 'tok-mac',
         'token_type' => 'MAC',
         'expires_in' => 60,
      ])));
      $Auth2 = $NonBearerOAuth->authorize($Server, $PublicClient, 'http://127.0.0.1:8765/cb', 'https://rs.example.com/mcp');
      $nonBearerRefused = false;
      try {
         $NonBearerOAuth->exchange($Server, $PublicClient, $Auth2, [
            'code' => 'c1',
            'state' => $Auth2->state,
            'iss' => 'https://as.example.com',
         ]);
      }
      catch (Failure $Failure) {
         $nonBearerRefused = $Failure->kind === Kinds::Token;
      }

      $NoRefreshGrant = new Grant('tok-only', null, 'https://rs.example.com/mcp', 'https://as.example.com', ['tools:read', 'tools:write']);
      $noRefreshRefused = false;
      try {
         $OAuth->refresh($Server, $PublicClient, $NoRefreshGrant);
      }
      catch (Failure $Failure) {
         $noRefreshRefused = $Failure->kind === Kinds::Token;
      }

      $OtherAS = new Server(
         issuer: 'https://other-as.example.com',
         authorization: 'https://other-as.example.com/authorize',
         token: 'https://other-as.example.com/token'
      );
      $crossIssuerRefused = false;
      try {
         $OAuth->refresh($OtherAS, $PublicClient, $Grant3);
      }
      catch (Failure $Failure) {
         $crossIssuerRefused = $Failure->kind === Kinds::Token;
      }

      // @ 7. client_secret_post sends client_id & client_secret in body without Authorization header
      $postCaptured = null;
      $PostOAuth = new OAuth(Fetcher: static function (Request $Request) use (&$postCaptured): Response {
         $postCaptured = $Request;

         return new Response(200, (string) json_encode([
            'access_token' => 'post-tok',
            'token_type' => 'Bearer',
         ]));
      });
      $PostClient = new Client(id: 'post-id', secret: 'post-secret', authentication: 'client_secret_post');
      $PostAuth = $PostOAuth->authorize($Server, $PostClient, 'https://app.example.com/cb', 'https://rs.example.com/mcp');
      $PostGrant = $PostOAuth->exchange($Server, $PostClient, $PostAuth, [
         'code' => 'post-code',
         'state' => $PostAuth->state,
         'iss' => 'https://as.example.com',
      ]);
      $postForm = [];
      parse_str((string) $postCaptured?->body, $postForm);
      yield assert(
         assertion: $nonBearerRefused
            && $noRefreshRefused
            && $crossIssuerRefused
            && $PostGrant->access === 'post-tok'
            && $PostGrant->refresh === null
            && isset($postCaptured->headers['Authorization']) === false
            && ($postForm['client_id'] ?? '') === 'post-id'
            && ($postForm['client_secret'] ?? '') === 'post-secret',
         description: 'Refuses non-Bearer tokens, missing refresh tokens, cross-issuer refresh, and supports client_secret_post'
      );

      // @ 8. Registration negative paths (RFC 7591 hardening + HTTP 400 error details + manual https->http downgrade refusals)
      $ServerNoReg = new Server('https://as.example.com', 'https://as.example.com/auth', 'https://as.example.com/token');
      $reg400Captured = null;
      try {
         (new OAuth(Fetcher: static fn (): Response => new Response(400, '{"error":"invalid_client_metadata","error_description":"bad"}')))
            ->register($Server, ['https://app.example.com/cb']);
      }
      catch (Failure $Failure) {
         $reg400Captured = $Failure;
      }

      $DowngradeRegServer = new Server(
         issuer: 'https://as.example.com',
         authorization: 'https://as.example.com/authorize',
         token: 'http://as.example.com/token',
         registration: 'http://as.example.com/register'
      );
      $downgradeCalls = 0;
      $InsecureCheckOAuth = new OAuth(
         Fetcher: static function () use (&$downgradeCalls): Response {
            $downgradeCalls++;

            return new Response(200, '{}');
         },
         insecure: true
      );

      $regFailures = [
         'missing registration_endpoint' => static fn () => $OAuth->register($ServerNoReg, ['https://app.example.com/cb']),
         'empty redirects' => static fn () => $OAuth->register($Server, []),
         'invalid redirect' => static fn () => $OAuth->register($Server, ['http://app.example.com/cb']),
         'unsupported auth method' => static fn () => $OAuth->register($Server, ['https://app.example.com/cb'], authentication: 'private_key_jwt'),
         'https issuer with http registration_endpoint' => static fn () => $InsecureCheckOAuth->register($DowngradeRegServer, ['https://app.example.com/cb']),
         'missing client_id' => static fn () => (new OAuth(Fetcher: static fn (): Response => new Response(201, '{}')))
            ->register($Server, ['https://app.example.com/cb']),
         'missing client_secret for basic' => static fn () => (new OAuth(Fetcher: static fn (): Response => new Response(201, '{"client_id":"c","token_endpoint_auth_method":"client_secret_basic"}')))
            ->register($Server, ['https://app.example.com/cb'], authentication: 'client_secret_basic'),
         'empty returned redirect_uris' => static fn () => (new OAuth(Fetcher: static fn (): Response => new Response(201, '{"client_id":"c","redirect_uris":[]}')))
            ->register($Server, ['https://app.example.com/cb']),
         'unrequested returned redirect_uri' => static fn () => (new OAuth(Fetcher: static fn (): Response => new Response(201, '{"client_id":"c","redirect_uris":["https://evil.example.com/cb"]}')))
            ->register($Server, ['https://app.example.com/cb']),
         'invalid registration_client_uri' => static fn () => (new OAuth(Fetcher: static fn (): Response => new Response(201, '{"client_id":"c","registration_client_uri":"http://as.example.com/reg/1"}')))
            ->register($Server, ['https://app.example.com/cb']),
         'fragment registration_client_uri' => static fn () => (new OAuth(Fetcher: static fn (): Response => new Response(201, '{"client_id":"c","registration_client_uri":"https://as.example.com/reg/1#x"}')))
            ->register($Server, ['https://app.example.com/cb']),
      ];
      $regUnexpected = [];
      foreach ($regFailures as $label => $Case) {
         try {
            $Case();
            $regUnexpected[] = $label;
         }
         catch (Failure $Failure) {
            if ($Failure->kind !== Kinds::Registration) {
               $regUnexpected[] = "{$label} ({$Failure->kind->value})";
            }
         }
      }
      yield assert(
         assertion: $regUnexpected === []
            && $reg400Captured !== null
            && $reg400Captured->kind === Kinds::Registration
            && $reg400Captured->status === 400
            && $reg400Captured->error === 'invalid_client_metadata'
            && $downgradeCalls === 0,
         description: 'Refuses all invalid RFC 7591 registration requests, surfaces HTTP 400 error details, and refuses https->http registration downgrade'
      );

      // @ 9. Token hardening: expires_in overflow, transient refresh error preserves Store, narrowed scope refresh, provide(force: true), exchange issuer/error & canonical re-normalization
      $OverflowOAuth = new OAuth(
         Fetcher: static fn (): Response => new Response(200, (string) json_encode([
            'access_token' => 'tok-ovf',
            'token_type' => 'Bearer',
            'expires_in' => PHP_INT_MAX,
         ])),
         Clock: new Clock(1_700_000_000)
      );
      $OvfAuth = $OverflowOAuth->authorize($Server, $PublicClient, 'http://127.0.0.1:8765/cb', 'https://rs.example.com/mcp');
      $overflowRefused = false;
      try {
         $OverflowOAuth->exchange($Server, $PublicClient, $OvfAuth, ['code' => 'c', 'state' => $OvfAuth->state, 'iss' => 'https://as.example.com']);
      }
      catch (Failure $Failure) {
         $overflowRefused = $Failure->kind === Kinds::Token;
      }

      // # Exchange issuer mismatch (with valid iss in callback + 0 network calls), https->http token downgrade on exchange/refresh, non-200 error & non-canonical manual Authorization->resource
      $issuerMismatchCalls = 0;
      $IssuerMismatchOAuth = new OAuth(Fetcher: static function () use (&$issuerMismatchCalls): Response {
         $issuerMismatchCalls++;

         return new Response(200, '{}');
      });
      $exchangeIssuerMismatch = false;
      try {
         $IssuerMismatchOAuth->exchange($OtherAS, $PublicClient, $OvfAuth, ['code' => 'c', 'state' => $OvfAuth->state, 'iss' => 'https://as.example.com']);
      }
      catch (Failure $Failure) {
         $exchangeIssuerMismatch = $Failure->kind === Kinds::Authorization
            && str_contains($Failure->getMessage(), 'issuer')
            && $issuerMismatchCalls === 0;
      }

      $exchangeDowngradeRefused = false;
      try {
         $InsecureCheckOAuth->exchange($DowngradeRegServer, $PublicClient, $OvfAuth, ['code' => 'c', 'state' => $OvfAuth->state, 'iss' => 'https://as.example.com']);
      }
      catch (Failure $Failure) {
         $exchangeDowngradeRefused = $Failure->kind === Kinds::Token;
      }
      $refreshDowngradeRefused = false;
      try {
         $InsecureCheckOAuth->refresh($DowngradeRegServer, $PublicClient, $Grant3);
      }
      catch (Failure $Failure) {
         $refreshDowngradeRefused = $Failure->kind === Kinds::Token;
      }

      $Non200OAuth = new OAuth(Fetcher: static fn (): Response => new Response(400, '{"error":"invalid_grant","error_description":"code expired"}'));
      $exchangeErrorCaptured = null;
      try {
         $Non200OAuth->exchange($Server, $PublicClient, $OvfAuth, ['code' => 'c', 'state' => $OvfAuth->state, 'iss' => 'https://as.example.com']);
      }
      catch (Failure $Failure) {
         $exchangeErrorCaptured = $Failure;
      }

      $UnnormAuth = new Authorization(
         URI: 'https://as.example.com/authorize?state=state-0123456789abcdef',
         state: 'state-0123456789abcdef',
         verifier: $OvfAuth->verifier,
         challenge: $OvfAuth->challenge,
         redirect: 'https://app.example.com/cb',
         resource: 'https://RS.EXAMPLE.COM:443/mcp',
         issuer: 'https://as.example.com'
      );
      $NormGrant = $PostOAuth->exchange($Server, $PostClient, $UnnormAuth, ['code' => 'c', 'state' => $UnnormAuth->state]);

      // # Transient 500 on refresh preserves stored Grant (only invalid_grant evicts) + narrowed scope refresh + provide(force: true)
      $TempStore = new Memory;
      $SeedGrant = new Grant('at-seed', 'rt-seed', 'https://rs.example.com/mcp', 'https://as.example.com', ['tools:read', 'tools:write'], 1_700_000_000, 1_700_000_900);
      $TempStore->save($SeedGrant);
      $TransientOAuth = new OAuth(
         Store: $TempStore,
         Fetcher: static fn (): Response => new Response(500, 'upstream error'),
         Clock: new Clock(1_700_000_000)
      );
      $transientPreserved = false;
      try {
         $TransientOAuth->refresh($Server, $PublicClient, $SeedGrant);
      }
      catch (Failure $Failure) {
         $transientPreserved = $Failure->kind === Kinds::Token
            && $Failure->status === 500
            && $TempStore->load('https://rs.example.com/mcp')?->access === 'at-seed';
      }

      $narrowForm = [];
      $narrowCalls = 0;
      $NarrowOAuth = new OAuth(
         Store: $TempStore,
         Fetcher: static function (Request $Request) use (&$narrowForm, &$narrowCalls): Response {
            $narrowCalls++;
            parse_str((string) $Request->body, $narrowForm);

            return new Response(200, (string) json_encode([
               'access_token' => "at-narrow-{$narrowCalls}",
               'token_type' => 'Bearer',
               'expires_in' => 600,
            ]));
         },
         Clock: new Clock(1_700_000_000)
      );
      $NarrowedGrant = $NarrowOAuth->refresh($Server, $PublicClient, $SeedGrant, scopes: ['tools:read']);
      $narrowScopeSent = $narrowForm['scope'] ?? '';
      $forcedToken = $NarrowOAuth->provide('https://rs.example.com/mcp', $Server, $PublicClient, force: true);
      $forcedWithoutMetadata = $NarrowOAuth->provide('https://rs.example.com/mcp', force: true);

      yield assert(
         assertion: $overflowRefused
            && $exchangeIssuerMismatch
            && $exchangeDowngradeRefused
            && $refreshDowngradeRefused
            && $downgradeCalls === 0
            && $exchangeErrorCaptured !== null
            && $exchangeErrorCaptured->kind === Kinds::Token
            && $exchangeErrorCaptured->error === 'invalid_grant'
            && $NormGrant->resource === 'https://rs.example.com/mcp'
            && $transientPreserved
            && $narrowScopeSent === 'tools:read'
            && $NarrowedGrant->access === 'at-narrow-1'
            && $NarrowedGrant->scopes === ['tools:read']
            && $forcedToken === 'at-narrow-2'
            && $narrowCalls === 2
            && $forcedWithoutMetadata === null,
         description: 'Guards expires_in overflow, exchange/refresh issuer & https->http downgrades, transient refresh retention, narrowed scopes, and forced provide()'
      );

      // @ 10. Value-object helpers, missing-Store fail-fast, Client::$confidential, OAuth config/setter guards
      $NoStoreOAuth = new OAuth;
      $provideNoStore = false;
      try {
         $NoStoreOAuth->provide('https://rs.example.com/mcp');
      }
      catch (Failure $Failure) {
         $provideNoStore = $Failure->kind === Kinds::Storage;
      }
      $bindNoStore = false;
      try {
         $NoStoreOAuth->bind('https://rs.example.com/mcp');
      }
      catch (Failure $Failure) {
         $bindNoStore = $Failure->kind === Kinds::Storage;
      }

      $TempStore->clear();
      $PublicWithSecret = new Client(id: 'pub-sec', secret: 'unused-secret', authentication: 'none');
      $configGuards = [
         'Remote + Fetcher' => static fn () => new OAuth(Remote: new Remote, Fetcher: static fn (): Response => new Response(200, '{}')),
         'Remote + insecure mismatch' => static fn () => new OAuth(Remote: new Remote(insecure: false), insecure: true),
         'Remote + private mismatch' => static fn () => new OAuth(Remote: new Remote(private: false), private: true),
         'negative leeway' => static fn () => new OAuth(leeway: -1),
         'huge leeway' => static fn () => new OAuth(leeway: 90_000),
      ];
      $guardMissed = [];
      foreach ($configGuards as $label => $Case) {
         try {
            $Case();
            $guardMissed[] = $label;
         }
         catch (InvalidArgumentException) {
            // expected
         }
      }

      yield assert(
         assertion: $provideNoStore
            && $bindNoStore
            && $TempStore->load('https://rs.example.com/mcp') === null
            && $NoRefreshGrant->check(9_999_999_999, 60) === true
            && $NoRefreshGrant->cover('tools:read') === true
            && $NoRefreshGrant->cover('tools:read', 'tools:write') === true
            && $NoRefreshGrant->cover('tools:admin') === false
            && $PublicWithSecret->confidential === false
            && $guardMissed === [],
         description: 'Covers Grant::cover/check(null expires), Memory::clear, Client::$confidential, missing-Store fail-fast, and OAuth constructor/leeway guards'
      );
   }
);
