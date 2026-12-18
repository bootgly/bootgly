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
use function parse_str;
use function parse_url;

use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Security\OAuth;
use Bootgly\API\Security\OAuth\Client;
use Bootgly\API\Security\OAuth\Failure;
use Bootgly\API\Security\OAuth\Failure\Kinds;
use Bootgly\API\Security\OAuth\Grant;
use Bootgly\API\Security\OAuth\Metadata;
use Bootgly\API\Security\OAuth\Metadata\Resource;
use Bootgly\API\Security\OAuth\Metadata\Server;
use Bootgly\API\Security\OAuth\Store;
use Bootgly\API\Security\OAuth\Stores\Memory;


return new Test(
   description: 'RFC 8707 cross-resource isolation, token hook binding, and 403 insufficient_scope step-up authorization',
   test: function () {
      $Clock = new Clock(1_700_000_000);
      $Store = new Memory;
      $OAuth = new OAuth(Store: $Store, Clock: $Clock, leeway: 30);

      $GrantA = new Grant(
         access: 'tok-resource-a',
         refresh: null,
         resource: 'https://a.example.com/mcp',
         issuer: 'https://as.example.com',
         scopes: ['tools:read'],
         issued: 1_700_000_000,
         expires: 1_700_000_300
      );
      $Store->save($GrantA);

      // @ 1. Canonical match returns Resource A token; every distinct resource returns null
      $HookA = $OAuth->bind('https://A.EXAMPLE.COM:443/mcp');
      $HookHost = $OAuth->bind('https://b.example.com/mcp');
      $HookPort = $OAuth->bind('https://a.example.com:8443/mcp');
      $HookPath = $OAuth->bind('https://a.example.com/other');
      $HookSubpath = $OAuth->bind('https://a.example.com/mcp/sub');
      $HookCasePath = $OAuth->bind('https://a.example.com/MCP');
      yield assert(
         assertion: $HookA() === 'tok-resource-a'
            && $HookHost() === null
            && $HookPort() === null
            && $HookPath() === null
            && $HookSubpath() === null
            && $HookCasePath() === null,
         description: 'Returns token only for canonical matching resource and never for another host, port, path, subpath or path case'
      );

      // @ 2. Defense-in-depth: even if a buggy Store returns Grant A when asked for Resource B, OAuth refuses to leak it!
      $LeakyStore = new class ($GrantA) implements Store {
         private Grant $Grant;


         public function __construct (Grant $Grant)
         {
            $this->Grant = $Grant;
         }

         public function load (string $resource): null|Grant
         {
            return $this->Grant;
         }

         public function save (Grant $Grant): void
         {
         }

         public function forget (string $resource): void
         {
         }
      };
      $Guarded = new OAuth(Store: $LeakyStore, Clock: $Clock);
      $crossResourceBlocked = false;
      try {
         $Guarded->bind('https://b.example.com/mcp')();
      }
      catch (Failure $Failure) {
         $crossResourceBlocked = $Failure->kind === Kinds::Resource;
      }
      yield assert(
         assertion: $crossResourceBlocked,
         description: 'Refuses to emit a token bound to resource A when a Store mistakenly returns it for resource B'
      );

      // @ 3. Expired non-refreshable grant returns null (never sends expired token); inside leeway without refresh still returns live token
      $Clock->advance(280); // 20s left (inside 30s leeway, not expired, no refresh_token)
      $stillLive = $HookA();
      $Clock->advance(20); // 0s left (expired)
      $expiredToken = $HookA();
      yield assert(
         assertion: $stillLive === 'tok-resource-a' && $expiredToken === null,
         description: 'Emits live token inside leeway when non-refreshable and returns null once expired'
      );

      // @ 4. Step-up authorization on 403 insufficient_scope merges existing + required scopes with fresh PKCE S256 & state
      $ResourceMeta = new Resource(
         resource: 'https://a.example.com/mcp',
         servers: ['https://as.example.com']
      );
      $ServerMeta = new Server(
         issuer: 'https://as.example.com',
         authorization: 'https://as.example.com/authorize',
         token: 'https://as.example.com/token',
         issuerResponse: true
      );
      $Metadata = new Metadata($ResourceMeta, $ServerMeta);
      $Client = new Client(id: 'cli-1', redirects: ['http://127.0.0.1:9000/cb']);

      $StepUp = $OAuth->upgrade(
         Challenge: 'Bearer error="insufficient_scope", scope="tools:write tools:admin tools:read", error_description="Admin scope required"',
         Metadata: $Metadata,
         Client: $Client,
         redirect: 'http://127.0.0.1:9000/cb',
         resource: 'https://a.example.com/mcp'
      );
      $SecondStepUp = $OAuth->upgrade(
         Challenge: 'Bearer error="insufficient_scope", scope="tools:write"',
         Metadata: $Metadata,
         Client: $Client,
         redirect: 'http://127.0.0.1:9000/cb',
         resource: 'https://a.example.com/mcp',
         scopes: ['tools:extra']
      );
      $parts = parse_url($StepUp->URI);
      $query = [];
      parse_str($parts['query'] ?? '', $query);
      yield assert(
         assertion: $StepUp->scopes === ['tools:read', 'tools:write', 'tools:admin']
            && ($query['scope'] ?? '') === 'tools:read tools:write tools:admin'
            && ($query['resource'] ?? '') === 'https://a.example.com/mcp'
            && ($query['code_challenge_method'] ?? '') === 'S256'
            && $StepUp->state !== $SecondStepUp->state
            && $StepUp->verifier !== $SecondStepUp->verifier
            && $SecondStepUp->scopes === ['tools:read', 'tools:write', 'tools:extra'],
         description: 'Builds 403 insufficient_scope step-up request merging existing and required scopes with fresh PKCE S256 and state'
      );

      // @ 5. Refuses non-insufficient_scope challenge, empty-scope challenge, cross-resource Grant in upgrade(), and mismatched Metadata in authorize()
      $wrongErrorRefused = false;
      try {
         $OAuth->upgrade('Bearer error="invalid_token", scope="tools:write"', $Metadata, $Client, 'http://127.0.0.1:9000/cb', 'https://a.example.com/mcp');
      }
      catch (Failure $Failure) {
         $wrongErrorRefused = $Failure->kind === Kinds::Scope && $Failure->error === 'invalid_token';
      }

      $noScopeRefused = false;
      try {
         $OAuth->upgrade('Bearer error="insufficient_scope"', $Metadata, $Client, 'http://127.0.0.1:9000/cb', 'https://a.example.com/mcp');
      }
      catch (Failure $Failure) {
         $noScopeRefused = $Failure->kind === Kinds::Scope;
      }

      $crossGrantRefused = false;
      try {
         $OAuth->upgrade(
            'Bearer error="insufficient_scope", scope="tools:write"',
            $ServerMeta,
            $Client,
            'http://127.0.0.1:9000/cb',
            'https://b.example.com/mcp',
            Grant: $GrantA
         );
      }
      catch (Failure $Failure) {
         $crossGrantRefused = $Failure->kind === Kinds::Resource;
      }

      $mismatchedMetaRefused = false;
      try {
         $OAuth->authorize($Metadata, $Client, 'http://127.0.0.1:9000/cb', 'https://b.example.com/mcp');
      }
      catch (Failure $Failure) {
         $mismatchedMetaRefused = $Failure->kind === Kinds::Resource;
      }

      yield assert(
         assertion: $wrongErrorRefused && $noScopeRefused && $crossGrantRefused && $mismatchedMetaRefused,
         description: 'Refuses wrong step-up error, missing scopes, cross-resource grant upgrade, and mismatched resource metadata'
      );
   }
);
