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
use function preg_match;
use function str_repeat;
use function strlen;
use InvalidArgumentException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Security\OAuth;
use Bootgly\API\Security\OAuth\Authorization;
use Bootgly\API\Security\OAuth\Client;
use Bootgly\API\Security\OAuth\Failure;
use Bootgly\API\Security\OAuth\Failure\Kinds;
use Bootgly\API\Security\OAuth\Metadata\Server;
use Bootgly\API\Security\OAuth\PKCE;


return new Test(
   description: 'PKCE S256 (RFC 7636), authorization URL with RFC 8707 resource, and RFC 9207 iss + state callback checks',
   test: function () {
      // @ RFC 7636 Appendix B official test vector
      $vectorVerifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
      $vectorChallenge = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
      $Vector = new PKCE($vectorVerifier);
      yield assert(
         assertion: $Vector->method === 'S256'
            && $Vector->challenge === $vectorChallenge
            && PKCE::derive($vectorVerifier) === $vectorChallenge
            && PKCE::verify($vectorVerifier, $vectorChallenge) === true
            && PKCE::verify($vectorVerifier, 'wrong-challenge') === false,
         description: 'Matches RFC 7636 Appendix B S256 test vector'
      );

      // @ Generated PKCE verifier meets RFC 7636 §4.1 length, charset and uniqueness
      $First = PKCE::generate();
      $Second = PKCE::generate(96);
      $shortRefused = false;
      try {
         new PKCE(str_repeat('a', 42));
      }
      catch (InvalidArgumentException) {
         $shortRefused = true;
      }
      $longRefused = false;
      try {
         new PKCE(str_repeat('a', 129));
      }
      catch (InvalidArgumentException) {
         $longRefused = true;
      }
      $badBytesRefused = false;
      try {
         PKCE::generate(16);
      }
      catch (InvalidArgumentException) {
         $badBytesRefused = true;
      }
      yield assert(
         assertion: strlen($First->verifier) === 43
            && strlen($Second->verifier) === 128
            && $First->verifier !== $Second->verifier
            && preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $First->verifier) === 1
            && PKCE::verify($First->verifier, $First->challenge) === true
            && $shortRefused && $longRefused && $badBytesRefused,
         description: 'Enforces RFC 7636 verifier bounds and generates unique CSPRNG S256 pairs'
      );

      // @ Authorization URL includes PKCE S256, state (>= 128 bits), RFC 8707 resource, and preserves endpoint query
      $Server = new Server(
         issuer: 'https://as.example.com',
         authorization: 'https://as.example.com/authorize?prompt=consent',
         token: 'https://as.example.com/token',
         issuerResponse: true
      );
      $Client = new Client(id: 'client-123', redirects: ['https://app.example.com/callback']);
      $OAuth = new OAuth;

      $Authorization = $OAuth->authorize(
         Metadata: $Server,
         Client: $Client,
         redirect: 'https://app.example.com/callback',
         resource: 'https://MCP.Example.com:443/v1',
         scopes: ['tools:read', 'tools:write', 'tools:read']
      );
      $parts = parse_url($Authorization->URI);
      $query = [];
      parse_str($parts['query'] ?? '', $query);
      yield assert(
         assertion: ($parts['host'] ?? '') === 'as.example.com'
            && ($query['prompt'] ?? '') === 'consent'
            && ($query['response_type'] ?? '') === 'code'
            && ($query['client_id'] ?? '') === 'client-123'
            && ($query['redirect_uri'] ?? '') === 'https://app.example.com/callback'
            && ($query['code_challenge_method'] ?? '') === 'S256'
            && ($query['code_challenge'] ?? '') === $Authorization->challenge
            && ($query['state'] ?? '') === $Authorization->state
            && strlen($Authorization->state) >= 43
            && ($query['resource'] ?? '') === 'https://mcp.example.com/v1'
            && ($query['scope'] ?? '') === 'tools:read tools:write'
            && $Authorization->issuerRequired === true
            && PKCE::verify($Authorization->verifier, $Authorization->challenge) === true,
         description: 'Builds authorization URL with S256 PKCE, high-entropy state, canonical RFC 8707 resource, and deduplicated scopes'
      );

      // @ Unregistered redirect URI, reserved OAuth query params on authorization_endpoint, invalid manual Server endpoints, and https->http downgrade are refused
      $unregisteredRefused = false;
      try {
         $OAuth->authorize($Server, $Client, 'https://evil.example.com/cb', 'https://mcp.example.com/v1');
      }
      catch (Failure $Failure) {
         $unregisteredRefused = $Failure->kind === Kinds::Authorization;
      }

      $pollutedEndpoints = [
         'direct PKCE downgrade' => 'https://as.example.com/authorize?code_challenge_method=plain',
         'plus-prefixed reserved key' => 'https://as.example.com/authorize?+scope=admin',
         'array-bracket reserved key' => 'https://as.example.com/authorize?redirect_uri[]=https://evil.example/cb',
         'dot-mangled reserved key' => 'https://as.example.com/authorize?redirect.uri=https://evil.example/cb',
         'semicolon-delimited reserved key' => 'https://as.example.com/authorize?foo=1;redirect_uri=https://evil.example/cb',
         'double-encoded reserved key' => 'https://as.example.com/authorize?%2573tate=fixed',
         'space-prefixed reserved key' => 'https://as.example.com/authorize?%20state=fixed',
         'reserved request_uri' => 'https://as.example.com/authorize?request_uri=https://evil.example/req',
         'reserved request' => 'https://as.example.com/authorize?request=eyJhbGciOiJub25lIn0',
         'reserved response_mode' => 'https://as.example.com/authorize?response_mode=fragment',
         'unmatched bracket response[mode' => 'https://as.example.com/authorize?response[mode=fragment',
         'unmatched bracket redirect[uri' => 'https://as.example.com/authorize?redirect[uri=https://evil.example/cb',
         'encoded unmatched bracket redirect%5buri' => 'https://as.example.com/authorize?redirect%5buri=https://evil.example/cb',
         'unmatched bracket code[challenge[method' => 'https://as.example.com/authorize?code[challenge[method=plain',
         'malformed percent escape in key' => 'https://as.example.com/authorize?%ZZ=1',
      ];
      $pollutedAccepted = [];
      foreach ($pollutedEndpoints as $label => $pollutedURI) {
         $PollutedServer = new Server(
            issuer: 'https://as.example.com',
            authorization: $pollutedURI,
            token: 'https://as.example.com/token'
         );
         try {
            $OAuth->authorize($PollutedServer, $Client, 'https://app.example.com/callback', 'https://mcp.example.com/v1');
            $pollutedAccepted[] = $label;
         }
         catch (Failure $Failure) {
            if ($Failure->kind !== Kinds::Authorization) {
               $pollutedAccepted[] = "{$label} (wrong kind: {$Failure->kind->value})";
            }
         }
      }

      $DowngradedServer = new Server(
         issuer: 'https://as.example.com',
         authorization: 'http://as.example.com/authorize',
         token: 'https://as.example.com/token'
      );
      $InsecureOAuth = new OAuth(insecure: true);
      $downgradeRefused = false;
      try {
         $InsecureOAuth->authorize($DowngradedServer, $Client, 'https://app.example.com/callback', 'https://mcp.example.com/v1');
      }
      catch (Failure $Failure) {
         $downgradeRefused = $Failure->kind === Kinds::Authorization;
      }

      // @ Authorization constructor deduplicates scopes preserving order
      $DedupAuth = new Authorization(
         URI: 'https://as.example.com/authorize?state=abc',
         state: 'state-0123456789abcdef',
         verifier: $vectorVerifier,
         challenge: $vectorChallenge,
         redirect: 'https://app.example.com/callback',
         resource: 'https://mcp.example.com/v1',
         issuer: 'https://as.example.com',
         scopes: ['b', 'a', 'b', 'c', 'a']
      );
      yield assert(
         assertion: $unregisteredRefused
            && $pollutedAccepted === []
            && $downgradeRefused
            && $DedupAuth->scopes === ['b', 'a', 'c'],
         description: 'Refuses unregistered redirect, reserved/mangled/semicolon/encoded query params on authorization_endpoint, https->http endpoint downgrade, and deduplicates Authorization scopes'
      );

      // @ Valid callback succeeds across array, full callback URL (including static redirect query params), and raw query string with unencoded `://` in `iss`
      $codeFromArray = $OAuth->validate($Authorization, [
         'code' => 'auth-code-1',
         'state' => $Authorization->state,
         'iss' => 'https://as.example.com',
      ]);
      $codeFromURL = $OAuth->validate(
         $Authorization,
         "https://app.example.com/callback?code=auth-code-2&state={$Authorization->state}&iss=https%3A%2F%2Fas.example.com"
      );
      $codeFromRawQuery = $OAuth->validate(
         $Authorization,
         "code=auth-code-3&state={$Authorization->state}&iss=https://as.example.com"
      );
      $codeFromPrefixedQuery = $OAuth->validate(
         $Authorization,
         "?code=auth-code-4&state={$Authorization->state}&iss=https://as.example.com"
      );

      $StaticQueryClient = new Client(id: 'client-sq', redirects: ['https://app.example.com/callback?provider=acme']);
      $StaticQueryAuth = $OAuth->authorize($Server, $StaticQueryClient, 'https://app.example.com/callback?provider=acme', 'https://mcp.example.com/v1');
      $codeFromStaticQuery = $OAuth->validate(
         $StaticQueryAuth,
         "https://app.example.com/callback?provider=acme&code=auth-code-5&state={$StaticQueryAuth->state}&iss=https%3A%2F%2Fas.example.com"
      );
      $codeFromRawStaticQuery = $OAuth->validate(
         $StaticQueryAuth,
         "provider=acme&code=auth-code-6&state={$StaticQueryAuth->state}&iss=https%3A%2F%2Fas.example.com"
      );
      $codeFromArrayStaticQuery = $OAuth->validate(
         $StaticQueryAuth,
         [
            'provider' => 'acme',
            'code' => 'auth-code-7',
            'state' => $StaticQueryAuth->state,
            'iss' => 'https://as.example.com',
         ]
      );
      yield assert(
         assertion: $codeFromArray === 'auth-code-1'
            && $codeFromURL === 'auth-code-2'
            && $codeFromRawQuery === 'auth-code-3'
            && $codeFromPrefixedQuery === 'auth-code-4'
            && $codeFromStaticQuery === 'auth-code-5'
            && $codeFromRawStaticQuery === 'auth-code-6'
            && $codeFromArrayStaticQuery === 'auth-code-7',
         description: 'Validates callbacks in array, full URL, and raw query string (including static redirect query params and unencoded iss URL)'
      );

      // @ Callback security refusals: state mismatch, missing required iss, iss mismatch, duplicate params, redirect bypasses, static query mismatch, fragments
      $ServerNoIssFlag = new Server(
         issuer: 'https://as.example.com',
         authorization: 'https://as.example.com/authorize',
         token: 'https://as.example.com/token',
         issuerResponse: false
      );
      $AuthOptionalIss = $OAuth->authorize($ServerNoIssFlag, $Client, 'https://app.example.com/callback', 'https://mcp.example.com/v1');

      $cases = [
         'state mismatch' => static fn (): string => $OAuth->validate($Authorization, [
            'code' => 'c',
            'state' => 'wrong-state-value-12345',
            'iss' => 'https://as.example.com',
         ]),
         'missing required RFC 9207 iss' => static fn (): string => $OAuth->validate($Authorization, [
            'code' => 'c',
            'state' => $Authorization->state,
         ]),
         'RFC 9207 iss mismatch (required)' => static fn (): string => $OAuth->validate($Authorization, [
            'code' => 'c',
            'state' => $Authorization->state,
            'iss' => 'https://evil-as.example.com',
         ]),
         'RFC 9207 iss mismatch (even when not advertised)' => static fn (): string => $OAuth->validate($AuthOptionalIss, [
            'code' => 'c',
            'state' => $AuthOptionalIss->state,
            'iss' => 'https://evil-as.example.com',
         ]),
         'duplicate callback query param' => static fn (): string => $OAuth->validate(
            $Authorization,
            "code=a&code=b&state={$Authorization->state}&iss=https%3A%2F%2Fas.example.com"
         ),
         'callback URL wrong host' => static fn (): string => $OAuth->validate(
            $Authorization,
            "https://evil.example.com/callback?code=a&state={$Authorization->state}&iss=https%3A%2F%2Fas.example.com"
         ),
         'protocol-relative callback bypass' => static fn (): string => $OAuth->validate(
            $Authorization,
            "//evil.example.com/callback?x=1&code=a&state={$Authorization->state}&iss=https%3A%2F%2Fas.example.com"
         ),
         'relative-path callback bypass' => static fn (): string => $OAuth->validate(
            $Authorization,
            "/wrong/path?x=1&code=a&state={$Authorization->state}&iss=https%3A%2F%2Fas.example.com"
         ),
         'unprefixed path before query' => static fn (): string => $OAuth->validate(
            $Authorization,
            "evil/cb?x=1&code=a&state={$Authorization->state}&iss=https%3A%2F%2Fas.example.com"
         ),
         'unprefixed path with equals before query' => static fn (): string => $OAuth->validate(
            $Authorization,
            "evil/a=1/cb?x=1&code=a&state={$Authorization->state}&iss=https%3A%2F%2Fas.example.com"
         ),
         'colon scheme-like prefix before ampersand' => static fn (): string => $OAuth->validate(
            $Authorization,
            "https:a=1&code=a&state={$Authorization->state}&iss=https%3A%2F%2Fas.example.com"
         ),
         'double leading question mark (raw query)' => static fn (): string => $OAuth->validate(
            $Authorization,
            "??x=1&code=a&state={$Authorization->state}&iss=https%3A%2F%2Fas.example.com"
         ),
         'double question mark (full URL)' => static fn (): string => $OAuth->validate(
            $Authorization,
            "https://app.example.com/callback??x=1&code=a&state={$Authorization->state}&iss=https%3A%2F%2Fas.example.com"
         ),
         'static redirect query param tampered (full URL)' => static fn (): string => $OAuth->validate(
            $StaticQueryAuth,
            "https://app.example.com/callback?provider=evil&code=a&state={$StaticQueryAuth->state}&iss=https%3A%2F%2Fas.example.com"
         ),
         'static redirect query param missing (full URL)' => static fn (): string => $OAuth->validate(
            $StaticQueryAuth,
            "https://app.example.com/callback?code=a&state={$StaticQueryAuth->state}&iss=https%3A%2F%2Fas.example.com"
         ),
         'static redirect query param tampered (raw query)' => static fn (): string => $OAuth->validate(
            $StaticQueryAuth,
            "provider=evil&code=a&state={$StaticQueryAuth->state}&iss=https%3A%2F%2Fas.example.com"
         ),
         'static redirect query param missing (raw query)' => static fn (): string => $OAuth->validate(
            $StaticQueryAuth,
            "code=a&state={$StaticQueryAuth->state}&iss=https%3A%2F%2Fas.example.com"
         ),
         'static redirect query param tampered (array)' => static fn (): string => $OAuth->validate(
            $StaticQueryAuth,
            [
               'provider' => 'evil',
               'code' => 'a',
               'state' => $StaticQueryAuth->state,
               'iss' => 'https://as.example.com',
            ]
         ),
         'static redirect query param missing (array)' => static fn (): string => $OAuth->validate(
            $StaticQueryAuth,
            [
               'code' => 'a',
               'state' => $StaticQueryAuth->state,
               'iss' => 'https://as.example.com',
            ]
         ),
         'callback with fragment' => static fn (): string => $OAuth->validate(
            $Authorization,
            "code=a&state={$Authorization->state}&iss=https%3A%2F%2Fas.example.com&x=1#frag"
         ),
      ];
      $passedUnexpectedly = [];
      foreach ($cases as $label => $Case) {
         try {
            $Case();
            $passedUnexpectedly[] = $label;
         }
         catch (Failure $Failure) {
            if ($Failure->kind !== Kinds::Authorization) {
               $passedUnexpectedly[] = "{$label} (wrong kind: {$Failure->kind->value})";
            }
         }
      }
      yield assert(
         assertion: $passedUnexpectedly === [],
         description: 'Refuses state mismatch, RFC 9207 iss omission/mismatch, duplicate params, wrong redirect URL, and fragments'
      );

      // @ OAuth error response surfaces error & sanitized description only after state check passes
      $errorCaptured = null;
      try {
         $OAuth->validate($Authorization, [
            'state' => $Authorization->state,
            'iss' => 'https://as.example.com',
            'error' => 'access_denied',
            'error_description' => "User\x1b[31m denied https://u:pw@as.example.com/help",
         ]);
      }
      catch (Failure $Failure) {
         $errorCaptured = $Failure;
      }
      yield assert(
         assertion: $errorCaptured !== null
            && $errorCaptured->kind === Kinds::Authorization
            && $errorCaptured->error === 'access_denied'
            && $errorCaptured->description === 'User\u001b[31m denied https://as.example.com/help',
         description: 'Surfaces OAuth callback error with control-escaped and URI-redacted description'
      );
   }
);
