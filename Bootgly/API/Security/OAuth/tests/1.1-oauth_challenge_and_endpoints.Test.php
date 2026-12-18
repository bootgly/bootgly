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
use InvalidArgumentException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Security\OAuth\Challenge;
use Bootgly\API\Security\OAuth\Endpoint;


return new Test(
   description: 'WWW-Authenticate Bearer parser and RFC 8707/9728/8414/8252 URI rules',
   test: function () {
      // @ Parse full RFC 9728 + RFC 6750 Bearer challenge with quoted escapes and commas
      $Challenge = Challenge::parse(
         'Bearer realm="mcp", resource_metadata="https://rs.example/.well-known/oauth-protected-resource/mcp", '
         . 'error="insufficient_scope", scope="tools:read tools:write tools:read", '
         . 'error_description="Need \"write\", and read"'
      );
      yield assert(
         assertion: $Challenge !== null
            && $Challenge->realm === 'mcp'
            && $Challenge->metadata === 'https://rs.example/.well-known/oauth-protected-resource/mcp'
            && $Challenge->error === 'insufficient_scope'
            && $Challenge->insufficient === true
            && $Challenge->scopes === ['tools:read', 'tools:write']
            && $Challenge->description === 'Need "write", and read',
         description: 'Parses Bearer challenge params, escapes, embedded commas, and deduplicates scopes'
      );

      // @ Multi-challenge header (non-Bearer before and after Bearer, including token68 with = / == padding) and bare Bearer
      $Multi = Challenge::parse(
         'Basic realm="ops", DPoP algs="ES256", bearer resource_metadata="https://rs.example/meta", scope=read'
      );
      $Token68Padded = Challenge::parse(
         'Basic dXNlcjpwYXNz==, Bearer resource_metadata="https://rs.example/padded", scope="read"'
      );
      $Token68SinglePad = Challenge::parse(
         'Custom YWJjZA=, Bearer scope="write"'
      );
      $Token68Unpadded = Challenge::parse(
         'Custom abc123, Bearer scope="admin"'
      );
      $Trailing = Challenge::parse(
         'Bearer error="invalid_token", Basic realm="ops"'
      );
      $TrailingToken68Padded = Challenge::parse(
         'Bearer error="invalid_token", Basic dXNlcjpwYXNz=='
      );
      $TrailingToken68Unpadded = Challenge::parse(
         'Bearer scope="read", Custom abc123'
      );
      $Bare = Challenge::parse('Bearer');
      $BareBeforeOther = Challenge::parse('Bearer, Basic realm="ops"');
      $MultiLine = Challenge::parse(['Basic realm="ops"', 'Bearer resource_metadata="https://rs.example/m"']);
      yield assert(
         assertion: $Multi !== null
            && $Multi->metadata === 'https://rs.example/meta'
            && $Multi->scopes === ['read']
            && $Token68Padded !== null
            && $Token68Padded->metadata === 'https://rs.example/padded'
            && $Token68Padded->scopes === ['read']
            && $Token68SinglePad !== null
            && $Token68SinglePad->scopes === ['write']
            && $Token68Unpadded !== null
            && $Token68Unpadded->scopes === ['admin']
            && $Trailing !== null
            && $Trailing->error === 'invalid_token'
            && $Trailing->insufficient === false
            && $TrailingToken68Padded !== null
            && $TrailingToken68Padded->error === 'invalid_token'
            && $TrailingToken68Padded->insufficient === false
            && $TrailingToken68Unpadded !== null
            && $TrailingToken68Unpadded->scopes === ['read']
            && $Bare !== null
            && $Bare->metadata === null
            && $Bare->scopes === []
            && $BareBeforeOther !== null
            && $BareBeforeOther->metadata === null
            && $MultiLine !== null
            && $MultiLine->metadata === 'https://rs.example/m',
         description: 'Extracts Bearer challenge from multi-challenge headers (including leading/trailing padded/unpadded non-Bearer token68), multi-line arrays, and bare Bearer'
      );

      // @ Malformed, injected, duplicate or non-Bearer challenges are refused
      $refused = [
         'non-Bearer only' => Challenge::parse('Basic realm="ops"'),
         'non-Bearer token68 only' => Challenge::parse('Basic dXNlcjpwYXNz=='),
         'duplicate param' => Challenge::parse('Bearer scope="a", scope="b"'),
         'duplicate Bearer' => Challenge::parse('Bearer realm="a", Bearer realm="b"'),
         'duplicate Bearer bare' => Challenge::parse('Bearer realm="a", Bearer'),
         'duplicate Bearer lines' => Challenge::parse(['Bearer realm="a"', 'Bearer realm="b"']),
         'unclosed quote' => Challenge::parse('Bearer resource_metadata="https://rs.example/meta'),
         'trailing garbage' => Challenge::parse('Bearer realm="a" junk'),
         'CRLF injection' => Challenge::parse("Bearer realm=\"a\"\r\nX-Injected: 1"),
         'NUL byte' => Challenge::parse("Bearer realm=\"a\0b\""),
         'Bearer token68 padded' => Challenge::parse('Bearer abc123=='),
         'Bearer token68 unpadded' => Challenge::parse('Bearer abc123'),
         'empty scope' => Challenge::parse('Bearer scope=""'),
         'invalid scope char' => Challenge::parse('Bearer scope="read \"bad\""'),
         'empty resource_metadata' => Challenge::parse('Bearer resource_metadata=""'),
      ];
      $accepted = [];
      foreach ($refused as $label => $Result) {
         if ($Result !== null) {
            $accepted[] = $label;
         }
      }
      yield assert(
         assertion: $accepted === [],
         description: 'Refuses malformed, injected, duplicate, or invalid Bearer challenges'
      );

      // @ RFC 8707 canonicalization: scheme/host lowercased, default port dropped, root slash dropped, path case kept
      yield assert(
         assertion: Endpoint::normalize('https://API.Example.COM:443/') === 'https://api.example.com'
            && Endpoint::normalize('https://api.example.com./mcp') === 'https://api.example.com/mcp'
            && Endpoint::normalize('https://api.example.com:8443/MCP') === 'https://api.example.com:8443/MCP'
            && Endpoint::normalize('http://127.0.0.1:80/mcp', insecure: true) === 'http://127.0.0.1/mcp'
            && Endpoint::normalize('http://[::1]:8080/mcp', insecure: true) === 'http://[::1]:8080/mcp',
         description: 'Canonicalizes RFC 8707 resource URIs consistently while preserving port and path case'
      );

      // @ Refuses fragments, userinfo, HTTP (by default), literal & percent-encoded dot-segments, encoded slashes/backslashes/NUL, and malformed hosts
      $invalidResources = [
         'fragment' => 'https://api.example.com/mcp#frag',
         'userinfo' => 'https://user:pass@api.example.com/mcp',
         'http default' => 'http://api.example.com/mcp',
         'dot-dot segment' => 'https://api.example.com/a/../mcp',
         'dot segment' => 'https://api.example.com/./mcp',
         'pct dot' => 'https://api.example.com/%2e/mcp',
         'pct upper dot' => 'https://api.example.com/%2E/mcp',
         'pct dot-dot' => 'https://api.example.com/a/%2e%2e/mcp',
         'mixed dot-dot' => 'https://api.example.com/a/.%2e/mcp',
         'pct slash' => 'https://api.example.com/a%2fb',
         'pct backslash' => 'https://api.example.com/a%5cb',
         'pct nul' => 'https://api.example.com/a%00b',
         'double-encoded dot-dot' => 'https://api.example.com/a/%252e%252e/mcp',
         'double-encoded slash' => 'https://api.example.com/a%252fb',
         'double-encoded backslash' => 'https://api.example.com/a%255cb',
         'double-encoded nul' => 'https://api.example.com/a%2500b',
         'bad pct escape' => 'https://api.example.com/a%2',
         'bad pct hex' => 'https://api.example.com/a%ZZ',
         'host double dot only' => 'https://../mcp',
         'host trailing double dot' => 'https://example.com../mcp',
         'host leading dot' => 'https://.example.com/mcp',
         'host consecutive dots' => 'https://api..example.com/mcp',
         'host pct encoded IPv4' => 'https://127%2e0%2e0%2e1/mcp',
         'host pct trailing dot' => 'https://example.com.%2e/mcp',
         'host sub-delim semicolon' => 'https://example.com;evil/mcp',
         'relative' => '/mcp',
         'javascript scheme' => 'javascript://api.example.com/%0aalert(1)',
      ];
      $badAccepted = [];
      foreach ($invalidResources as $label => $raw) {
         try {
            Endpoint::normalize($raw);
            $badAccepted[] = $label;
         }
         catch (InvalidArgumentException) {
            // expected
         }
      }
      yield assert(
         assertion: $badAccepted === []
            && Endpoint::normalize('https://api.example.com/tenant%201/mcp') === 'https://api.example.com/tenant%201/mcp'
            && Endpoint::normalize('https://api.example.com/discount/50%25') === 'https://api.example.com/discount/50%25',
         description: 'Refuses fragments, userinfo, HTTP, literal/single/double-encoded dot-segments/slashes/backslashes/NUL, malformed pct escapes and malformed/encoded/sub-delim hosts while allowing legitimate 50%25'
      );

      // @ RFC 8414 issuer forbids query components; RFC 8252 permits loopback HTTP redirect URIs
      $issuerQueryRefused = false;
      try {
         Endpoint::validate('https://as.example.com?tenant=1', query: false);
      }
      catch (InvalidArgumentException) {
         $issuerQueryRefused = true;
      }
      $nonLoopbackRedirectRefused = false;
      try {
         Endpoint::redirect('http://app.example.com/cb');
      }
      catch (InvalidArgumentException) {
         $nonLoopbackRedirectRefused = true;
      }
      yield assert(
         assertion: $issuerQueryRefused
            && $nonLoopbackRedirectRefused
            && Endpoint::redirect('https://app.example.com/cb') === 'https://app.example.com/cb'
            && Endpoint::redirect('http://127.0.0.1:8765/cb') === 'http://127.0.0.1:8765/cb'
            && Endpoint::redirect('http://[::1]:8765/cb') === 'http://[::1]:8765/cb',
         description: 'Rejects query on issuers and allows HTTPS + RFC 8252 loopback HTTP redirects'
      );

      // @ RFC 9728 §3.1 well-known derivation (preserving path and query) & §3.3 exact resource matching
      $protectedPath = Endpoint::discover('https://rs.example.com/api/mcp');
      $protectedQuery = Endpoint::discover('https://rs.example.com/api/mcp?org=42');
      $protectedRootQuery = Endpoint::discover('https://rs.example.com/?org=42');
      $protectedRoot = Endpoint::discover('https://rs.example.com/');
      yield assert(
         assertion: $protectedPath === [
            ['URI' => 'https://rs.example.com/.well-known/oauth-protected-resource/api/mcp', 'root' => false],
            ['URI' => 'https://rs.example.com/.well-known/oauth-protected-resource', 'root' => true],
         ]
            && $protectedQuery === [
               ['URI' => 'https://rs.example.com/.well-known/oauth-protected-resource/api/mcp?org=42', 'root' => false],
               ['URI' => 'https://rs.example.com/.well-known/oauth-protected-resource', 'root' => true],
            ]
            && $protectedRootQuery === [
               ['URI' => 'https://rs.example.com/.well-known/oauth-protected-resource?org=42', 'root' => false],
               ['URI' => 'https://rs.example.com/.well-known/oauth-protected-resource', 'root' => true],
            ]
            && $protectedRoot === [
               ['URI' => 'https://rs.example.com/.well-known/oauth-protected-resource', 'root' => true],
            ]
            && Endpoint::match('https://rs.example.com/mcp', 'https://rs.example.com/mcp') === true
            && Endpoint::match('https://rs.example.com/mcp', 'https://rs.example.com/mcp/') === true
            && Endpoint::match('https://rs.example.com/mcp', 'https://rs.example.com', root: false) === false
            && Endpoint::match('https://rs.example.com/mcp', 'https://rs.example.com', root: true) === true
            && Endpoint::match('https://rs.example.com/mcp', 'https://RS.example.com/mcp', root: true) === false
            && Endpoint::match('https://rs.example.com/mcp', 'https://rs.example.com:443/mcp', root: true) === false
            && Endpoint::match('https://rs.example.com/mcp', 'https://other.example.com/mcp', root: true) === false,
         description: 'Derives RFC 9728 well-known URLs and enforces strict §3.3 resource matching'
      );

      // @ RFC 8414 §3 + OIDC Discovery well-known URL derivation
      yield assert(
         assertion: Endpoint::locate('https://as.example.com') === [
            'https://as.example.com/.well-known/oauth-authorization-server',
            'https://as.example.com/.well-known/openid-configuration',
         ]
            && Endpoint::locate('https://as.example.com/tenant1') === [
               'https://as.example.com/.well-known/oauth-authorization-server/tenant1',
               'https://as.example.com/.well-known/openid-configuration/tenant1',
               'https://as.example.com/tenant1/.well-known/openid-configuration',
            ],
         description: 'Derives RFC 8414 path-insertion and OIDC Discovery fallback URIs'
      );
   }
);
