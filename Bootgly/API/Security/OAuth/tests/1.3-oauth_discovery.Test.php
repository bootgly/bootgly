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


use function assert;
use function json_encode;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Security\OAuth;
use Bootgly\API\Security\OAuth\Failure;
use Bootgly\API\Security\OAuth\Failure\Kinds;
use Bootgly\API\Security\OAuth\Metadata\Resource;
use Bootgly\API\Security\OAuth\Remote\Request;
use Bootgly\API\Security\OAuth\Remote\Response;


return new Test(
   description: 'RFC 9728 Protected Resource Metadata and RFC 8414 Authorization Server Metadata discovery and refusal policies',
   test: function () {
      // @ 1. Discovery starting from 401 WWW-Authenticate resource_metadata -> RFC 8414 path-inserted issuer
      $seen = [];
      $OAuth = new OAuth(Fetcher: static function (Request $Request) use (&$seen): Response {
         $seen[] = "{$Request->method} {$Request->URI}";

         return match ($Request->URI) {
            'https://rs.example.com/meta/mcp.json' => new Response(200, (string) json_encode([
               'resource' => 'https://rs.example.com/mcp',
               'authorization_servers' => ['https://auth.example.com/org1'],
               'scopes_supported' => ['mcp:tools', 'mcp:read'],
               'resource_name' => 'Demo MCP',
            ])),
            'https://auth.example.com/.well-known/oauth-authorization-server/org1' => new Response(200, (string) json_encode([
               'issuer' => 'https://auth.example.com/org1',
               'authorization_endpoint' => 'https://auth.example.com/org1/authorize',
               'token_endpoint' => 'https://auth.example.com/org1/token',
               'registration_endpoint' => 'https://auth.example.com/org1/register',
               'code_challenge_methods_supported' => ['S256'],
               'authorization_response_iss_parameter_supported' => true,
               'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic'],
            ])),
            default => new Response(404, ''),
         };
      });

      $Metadata = $OAuth->discover(
         resource: 'https://rs.example.com/mcp',
         Challenge: 'Bearer error="invalid_token", resource_metadata="https://rs.example.com/meta/mcp.json"'
      );
      yield assert(
         assertion: $Metadata->Resource->resource === 'https://rs.example.com/mcp'
            && $Metadata->Resource->servers === ['https://auth.example.com/org1']
            && $Metadata->Resource->scopes === ['mcp:tools', 'mcp:read']
            && $Metadata->Server->issuer === 'https://auth.example.com/org1'
            && $Metadata->Server->authorization === 'https://auth.example.com/org1/authorize'
            && $Metadata->Server->token === 'https://auth.example.com/org1/token'
            && $Metadata->Server->registration === 'https://auth.example.com/org1/register'
            && $Metadata->Server->issuerResponse === true
            && $seen === [
               'GET https://rs.example.com/meta/mcp.json',
               'GET https://auth.example.com/.well-known/oauth-authorization-server/org1',
            ],
         description: 'Discovers RFC 9728 metadata from 401 resource_metadata and RFC 8414 path-inserted AS metadata'
      );

      // @ 2. Fallback through 404 path-inserted well-known -> root well-known (accepting origin) -> OIDC Discovery fallback
      $fallbackSeen = [];
      $Fallback = new OAuth(Fetcher: static function (Request $Request) use (&$fallbackSeen): Response {
         $fallbackSeen[] = $Request->URI;

         return match ($Request->URI) {
            'https://rs.example.com/.well-known/oauth-protected-resource' => new Response(200, (string) json_encode([
               'resource' => 'https://rs.example.com',
               'authorization_servers' => ['https://idp.example.com'],
            ])),
            'https://idp.example.com/.well-known/openid-configuration' => new Response(200, (string) json_encode([
               'issuer' => 'https://idp.example.com',
               'authorization_endpoint' => 'https://idp.example.com/auth',
               'token_endpoint' => 'https://idp.example.com/token',
               'code_challenge_methods_supported' => ['S256'],
            ])),
            default => new Response(404, ''),
         };
      });
      $Discovered = $Fallback->discover('https://rs.example.com/api/mcp');
      yield assert(
         assertion: $Discovered->Resource->resource === 'https://rs.example.com'
            && $Discovered->Server->issuer === 'https://idp.example.com'
            && $fallbackSeen === [
               'https://rs.example.com/.well-known/oauth-protected-resource/api/mcp',
               'https://rs.example.com/.well-known/oauth-protected-resource',
               'https://idp.example.com/.well-known/oauth-authorization-server',
               'https://idp.example.com/.well-known/openid-configuration',
            ],
         description: 'Falls back to root RFC 9728 well-known (origin match) and OIDC Discovery on 404'
      );

      // @ 3. RFC 9728 §3.3 mismatch on resource_metadata MUST abort immediately without falling back to well-known
      $mismatchCalls = [];
      $MismatchRS = new OAuth(Fetcher: static function (Request $Request) use (&$mismatchCalls): Response {
         $mismatchCalls[] = $Request->URI;

         return match ($Request->URI) {
            'https://rs.example.com/meta.json' => new Response(200, (string) json_encode([
               'resource' => 'https://other.example.com/mcp',
               'authorization_servers' => ['https://auth.example.com'],
            ])),
            default => new Response(200, (string) json_encode([
               'resource' => 'https://rs.example.com/mcp',
               'authorization_servers' => ['https://auth.example.com'],
            ])),
         };
      });
      $rsMismatchRefused = false;
      try {
         $MismatchRS->probe('https://rs.example.com/mcp', 'Bearer resource_metadata="https://rs.example.com/meta.json"');
      }
      catch (Failure $Failure) {
         $rsMismatchRefused = $Failure->kind === Kinds::Discovery;
      }
      yield assert(
         assertion: $rsMismatchRefused && $mismatchCalls === ['https://rs.example.com/meta.json'],
         description: 'Aborts RFC 9728 discovery immediately on §3.3 resource mismatch without falling through'
      );

      // @ 4. RFC 8414 §3.3 issuer mismatch MUST abort immediately without falling back to OIDC Discovery
      $issuerCalls = [];
      $MismatchAS = new OAuth(Fetcher: static function (Request $Request) use (&$issuerCalls): Response {
         $issuerCalls[] = $Request->URI;

         return new Response(200, (string) json_encode([
            'issuer' => 'https://evil-as.example.com',
            'authorization_endpoint' => 'https://auth.example.com/auth',
            'token_endpoint' => 'https://auth.example.com/token',
            'code_challenge_methods_supported' => ['S256'],
         ]));
      });
      $asMismatchRefused = false;
      try {
         $MismatchAS->describe('https://auth.example.com');
      }
      catch (Failure $Failure) {
         $asMismatchRefused = $Failure->kind === Kinds::Discovery;
      }
      yield assert(
         assertion: $asMismatchRefused && $issuerCalls === ['https://auth.example.com/.well-known/oauth-authorization-server'],
         description: 'Aborts RFC 8414 discovery immediately on exact issuer mismatch without falling through'
      );

      // @ 5. Mandatory PKCE S256 refusal: omits code_challenge_methods_supported OR advertises only plain
      $NoPKCE = new OAuth(Fetcher: static fn (): Response => new Response(200, (string) json_encode([
         'issuer' => 'https://auth.example.com',
         'authorization_endpoint' => 'https://auth.example.com/auth',
         'token_endpoint' => 'https://auth.example.com/token',
      ])));
      $PlainOnly = new OAuth(Fetcher: static fn (): Response => new Response(200, (string) json_encode([
         'issuer' => 'https://auth.example.com',
         'authorization_endpoint' => 'https://auth.example.com/auth',
         'token_endpoint' => 'https://auth.example.com/token',
         'code_challenge_methods_supported' => ['plain'],
      ])));
      $omittedRefused = false;
      try {
         $NoPKCE->describe('https://auth.example.com');
      }
      catch (Failure $Failure) {
         $omittedRefused = $Failure->kind === Kinds::Discovery;
      }
      $plainRefused = false;
      try {
         $PlainOnly->describe('https://auth.example.com');
      }
      catch (Failure $Failure) {
         $plainRefused = $Failure->kind === Kinds::Discovery;
      }
      yield assert(
         assertion: $omittedRefused && $plainRefused,
         description: 'Refuses authorization servers that omit code_challenge_methods_supported or advertise only plain'
      );

      // @ 6. Invalid endpoint URIs (HTTP, userinfo, fragment) and unlisted issuer selection are refused
      $badEndpoints = [
         'http token_endpoint' => [
            'issuer' => 'https://auth.example.com',
            'authorization_endpoint' => 'https://auth.example.com/auth',
            'token_endpoint' => 'http://auth.example.com/token',
            'code_challenge_methods_supported' => ['S256'],
         ],
         'userinfo authorization_endpoint' => [
            'issuer' => 'https://auth.example.com',
            'authorization_endpoint' => 'https://u:p@auth.example.com/auth',
            'token_endpoint' => 'https://auth.example.com/token',
            'code_challenge_methods_supported' => ['S256'],
         ],
         'fragment registration_endpoint' => [
            'issuer' => 'https://auth.example.com',
            'authorization_endpoint' => 'https://auth.example.com/auth',
            'token_endpoint' => 'https://auth.example.com/token',
            'registration_endpoint' => 'https://auth.example.com/reg#x',
            'code_challenge_methods_supported' => ['S256'],
         ],
         'reserved OAuth query param on authorization_endpoint' => [
            'issuer' => 'https://auth.example.com',
            'authorization_endpoint' => 'https://auth.example.com/auth?state=pinned',
            'token_endpoint' => 'https://auth.example.com/token',
            'code_challenge_methods_supported' => ['S256'],
         ],
      ];
      $badEndpointPassed = [];
      foreach ($badEndpoints as $label => $doc) {
         $Bad = new OAuth(Fetcher: static fn (): Response => new Response(200, (string) json_encode($doc)));
         try {
            $Bad->describe('https://auth.example.com');
            $badEndpointPassed[] = $label;
         }
         catch (Failure $Failure) {
            if ($Failure->kind !== Kinds::Discovery) {
               $badEndpointPassed[] = $label;
            }
         }
      }
      $unlistedRefused = false;
      try {
         $OAuth->discover(
            resource: 'https://rs.example.com/mcp',
            Challenge: 'Bearer resource_metadata="https://rs.example.com/meta/mcp.json"',
            issuer: 'https://other-as.example.com'
         );
      }
      catch (Failure $Failure) {
         $unlistedRefused = $Failure->kind === Kinds::Discovery;
      }

      // @ 7. Even under insecure: true, an https:// resource or https:// issuer MUST NOT downgrade to http:// metadata, issuers, or endpoints
      $insecureCalls = [];
      $InsecureOAuth = new OAuth(
         Fetcher: static function (Request $Request) use (&$insecureCalls): Response {
            $insecureCalls[] = $Request->URI;

            return match ($Request->URI) {
               'http://rs.example.com/meta.json' => new Response(200, (string) json_encode([
                  'resource' => 'https://rs.example.com/mcp',
                  'authorization_servers' => ['https://auth.example.com'],
               ])),
               'https://rs.example.com/.well-known/oauth-protected-resource/mcp' => new Response(200, (string) json_encode([
                  'resource' => 'https://rs.example.com/mcp',
                  'authorization_servers' => ['http://auth.example.com'],
               ])),
               'https://auth.example.com/.well-known/oauth-authorization-server' => new Response(200, (string) json_encode([
                  'issuer' => 'https://auth.example.com',
                  'authorization_endpoint' => 'https://auth.example.com/auth',
                  'token_endpoint' => 'http://auth.example.com/token',
                  'code_challenge_methods_supported' => ['S256'],
               ])),
               default => new Response(404, ''),
            };
         },
         insecure: true
      );
      $httpChallengeOnHttpsRefused = false;
      try {
         $InsecureOAuth->probe('https://rs.example.com/mcp', 'Bearer resource_metadata="http://rs.example.com/meta.json"');
      }
      catch (Failure $Failure) {
         $httpChallengeOnHttpsRefused = $Failure->kind === Kinds::Discovery && $insecureCalls === [];
      }
      $httpIssuerOnHttpsRefused = false;
      try {
         $InsecureOAuth->probe('https://rs.example.com/mcp');
      }
      catch (Failure $Failure) {
         $httpIssuerOnHttpsRefused = $Failure->kind === Kinds::Discovery;
      }
      $directResourceDowngradeRefused = false;
      try {
         Resource::parse(
            [
               'resource' => 'https://rs.example.com/mcp',
               'authorization_servers' => ['http://auth.example.com'],
            ],
            resource: 'https://rs.example.com/mcp',
            root: false,
            insecure: true
         );
      }
      catch (Failure $Failure) {
         $directResourceDowngradeRefused = $Failure->kind === Kinds::Discovery;
      }
      $httpEndpointOnHttpsIssuerRefused = false;
      try {
         $InsecureOAuth->describe('https://auth.example.com');
      }
      catch (Failure $Failure) {
         $httpEndpointOnHttpsIssuerRefused = $Failure->kind === Kinds::Discovery;
      }

      // @ 8. RFC 9728 §3.1 query-preserving discovery candidate
      $querySeen = [];
      $QueryDiscovery = new OAuth(Fetcher: static function (Request $Request) use (&$querySeen): Response {
         $querySeen[] = $Request->URI;

         return new Response(200, (string) json_encode([
            'resource' => 'https://rs.example.com/mcp?tenant=7',
            'authorization_servers' => ['https://auth.example.com'],
         ]));
      });
      $QueryResource = $QueryDiscovery->probe('https://rs.example.com/mcp?tenant=7');

      yield assert(
         assertion: $badEndpointPassed === []
            && $unlistedRefused
            && $httpChallengeOnHttpsRefused
            && $httpIssuerOnHttpsRefused
            && $directResourceDowngradeRefused
            && $httpEndpointOnHttpsIssuerRefused
            && $QueryResource->resource === 'https://rs.example.com/mcp?tenant=7'
            && $querySeen === ['https://rs.example.com/.well-known/oauth-protected-resource/mcp?tenant=7'],
         description: 'Refuses invalid/polluted endpoints, unlisted issuers, https->http downgrades under insecure: true (including direct Resource::parse), and preserves query in RFC 9728 discovery'
      );
   }
);
