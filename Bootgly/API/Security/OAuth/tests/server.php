<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

/**
 * Independent local HTTP/1.1 OAuth 2.1 Authorization Server + Protected Resource
 * Server test fixture on `127.0.0.1:0`.
 *
 * Modes:
 * - Default (`php server.php`): writes `<port>\n` on stdout and serves:
 *   - Protected Resource A (`/mcp-a`, `/mcp-a/admin`) whose RFC 9728 metadata
 *     is served ONLY at `/meta/mcp-a.json` (advertised by `401 WWW-Authenticate`
 *     `resource_metadata`; `/.well-known/oauth-protected-resource*` returns 404)
 *   - Protected Resource B (`/mcp-b`, tracks whether any Authorization arrives)
 *   - Compliant OAuth 2.1 AS (`/as`): RFC 8414 metadata (`S256`, `iss` supported),
 *     RFC 7591 `/as/register`, `/as/authorize`, `/as/token` (real SHA-256 PKCE
 *     `S256` verification, non-rotated first refresh, rotated subsequent refreshes)
 *   - Non-compliant AS (`/as-no-s256`): advertises only `plain`, omitting `S256`
 *   - Non-compliant AS (`/as-omit-pkce`): omits `code_challenge_methods_supported`
 *   - Mismatched-issuer metadata AS (`/as-meta-bad-iss`): RFC 8414 doc returns wrong `issuer`
 *   - Bad-issuer callback AS (`/as-bad-iss`): emits mismatched `iss` in authorize redirect
 *   - Security-harness endpoints for `1.7-oauth_remote_security.Test.php`
 * - TLS downgrade mode (`php server.php --tls-downgrade <cert.pem>`): binds a
 *   loopback TLS listener + plaintext HTTP listener, writes `<tlsPort> <httpPort>\n`,
 *   serves `/ok` (200) and `/downgrade` (302 → `http://127.0.0.1:<httpPort>/attacker`)
 *   on TLS, and counts `/attacker` hits on HTTP (`/hits` returns JSON count).
 * - Two-listener SSRF mode (`php server.php --two-listener`): binds `127.0.0.1:0`
 *   (modeled public origin) + `127.0.0.2:0` (private target), writes `<pubPort> <privPort>\n`,
 *   serves a public AS advertising private `127.0.0.2` registration/token endpoints,
 *   and counts any hit arriving on `127.0.0.2` (`/hits` on `127.0.0.1`).
 */

$respond = static function ($Connection, int $status, array $headers, string $body): void {
   $wire = "HTTP/1.1 {$status} Status\r\n";
   foreach ($headers as $field => $value) {
      $wire .= "{$field}: {$value}\r\n";
   }
   $wire .= 'Content-Length: ' . strlen($body) . "\r\nConnection: close\r\n\r\n{$body}";
   @fwrite($Connection, $wire);
};

$readRequest = static function ($Connection): null|array {
   stream_set_timeout($Connection, 5);
   $buffer = '';
   while (($end = strpos($buffer, "\r\n\r\n")) === false) {
      $chunk = @fread($Connection, 65536);
      if ($chunk === '' || $chunk === false) {
         break;
      }
      $buffer .= $chunk;
   }
   if (($end = strpos($buffer, "\r\n\r\n")) === false) {
      return null;
   }
   $head = substr($buffer, 0, $end);
   $buffer = substr($buffer, $end + 4);
   $lines = explode("\r\n", $head);
   [$method, $target] = explode(' ', (string) array_shift($lines)) + ['GET', '/'];
   $headers = [];
   foreach ($lines as $line) {
      $colon = strpos($line, ':');
      if ($colon !== false) {
         $headers[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
      }
   }
   $length = (int) ($headers['content-length'] ?? 0);
   while (strlen($buffer) < $length) {
      $chunk = @fread($Connection, 65536);
      if ($chunk === '' || $chunk === false) {
         break;
      }
      $buffer .= $chunk;
   }
   $body = substr($buffer, 0, $length);
   $parts = parse_url($target);
   $path = (string) ($parts['path'] ?? '/');
   $query = [];
   parse_str((string) ($parts['query'] ?? ''), $query);

   return [$method, $path, $query, $headers, $body];
};

// # Mode 2: Loopback TLS + HTTP downgrade harness (`--tls-downgrade <cert.pem>`)
if (($argv[1] ?? '') === '--tls-downgrade' && isset($argv[2])) {
   $certificate = (string) $argv[2];
   $TLSContext = stream_context_create([
      'ssl' => [
         'local_cert' => $certificate,
         'verify_peer' => false,
         'allow_self_signed' => true,
      ],
   ]);
   $TLSServer = @stream_socket_server(
      'tls://127.0.0.1:0',
      $code,
      $message,
      STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
      $TLSContext
   );
   $HTTPServer = @stream_socket_server('tcp://127.0.0.1:0', $hCode, $hMessage);
   if ($TLSServer === false || $HTTPServer === false) {
      fwrite(STDERR, "server.php: failed to bind TLS/HTTP listeners ({$message} / {$hMessage})\n");
      exit(1);
   }
   $tlsName = (string) stream_socket_get_name($TLSServer, false);
   $httpName = (string) stream_socket_get_name($HTTPServer, false);
   $tlsPort = (int) substr($tlsName, strrpos($tlsName, ':') + 1);
   $httpPort = (int) substr($httpName, strrpos($httpName, ':') + 1);

   fwrite(STDOUT, "{$tlsPort} {$httpPort}\n");
   fflush(STDOUT);
   stream_set_blocking(STDIN, false);

   $attackerHits = 0;
   while (true) {
      $Readable = [$TLSServer, $HTTPServer, STDIN];
      $Writable = null;
      $Except = null;
      if (@stream_select($Readable, $Writable, $Except, 0, 50_000) === false) {
         continue;
      }
      if (in_array(STDIN, $Readable, true)) {
         $chunk = fread(STDIN, 1024);
         if ($chunk === '' && feof(STDIN)) {
            break;
         }
      }
      if (in_array($TLSServer, $Readable, true)) {
         $Connection = @stream_socket_accept($TLSServer, 1);
         if ($Connection !== false) {
            $parsed = $readRequest($Connection);
            if ($parsed !== null) {
               [, $path] = $parsed;
               if ($path === '/downgrade') {
                  $respond($Connection, 302, ['Location' => "http://127.0.0.1:{$httpPort}/attacker"], '');
               }
               else if ($path === '/ok') {
                  $respond($Connection, 200, ['Content-Type' => 'application/json'], '{"tls":"ok"}');
               }
               else {
                  $respond($Connection, 404, ['Content-Type' => 'text/plain'], 'Not Found');
               }
            }
            @fclose($Connection);
         }
      }
      if (in_array($HTTPServer, $Readable, true)) {
         $Connection = @stream_socket_accept($HTTPServer, 1);
         if ($Connection !== false) {
            $parsed = $readRequest($Connection);
            if ($parsed !== null) {
               [, $path] = $parsed;
               if ($path === '/hits') {
                  $respond($Connection, 200, ['Content-Type' => 'application/json'], (string) json_encode(['hits' => $attackerHits]));
               }
               else {
                  $attackerHits++;
                  $respond($Connection, 200, ['Content-Type' => 'application/json'], '{"downgraded":true}');
               }
            }
            @fclose($Connection);
         }
      }
   }

   @fclose($TLSServer);
   @fclose($HTTPServer);
   exit(0);
}

// # Mode 3: Two-listener SSRF harness (`--two-listener`: 127.0.0.1 modeled public, 127.0.0.2 private)
if (($argv[1] ?? '') === '--two-listener') {
   $PublicServer = @stream_socket_server('tcp://127.0.0.1:0', $pCode, $pMessage);
   $PrivateServer = @stream_socket_server('tcp://127.0.0.2:0', $sCode, $sMessage);
   if ($PublicServer === false || $PrivateServer === false) {
      fwrite(STDERR, "server.php: failed to bind two listeners ({$pMessage} / {$sMessage})\n");
      exit(1);
   }
   $pubName = (string) stream_socket_get_name($PublicServer, false);
   $privName = (string) stream_socket_get_name($PrivateServer, false);
   $pubPort = (int) substr($pubName, strrpos($pubName, ':') + 1);
   $privPort = (int) substr($privName, strrpos($privName, ':') + 1);
   $pubOrigin = "http://127.0.0.1:{$pubPort}";
   $privOrigin = "http://127.0.0.2:{$privPort}";

   fwrite(STDOUT, "{$pubPort} {$privPort}\n");
   fflush(STDOUT);
   stream_set_blocking(STDIN, false);

   $privateHits = 0;
   while (true) {
      $Readable = [$PublicServer, $PrivateServer, STDIN];
      $Writable = null;
      $Except = null;
      if (@stream_select($Readable, $Writable, $Except, 0, 50_000) === false) {
         continue;
      }
      if (in_array(STDIN, $Readable, true)) {
         $chunk = fread(STDIN, 1024);
         if ($chunk === '' && feof(STDIN)) {
            break;
         }
      }
      if (in_array($PublicServer, $Readable, true)) {
         $Connection = @stream_socket_accept($PublicServer, 1);
         if ($Connection !== false) {
            $parsed = $readRequest($Connection);
            if ($parsed !== null) {
               [, $path] = $parsed;
               if ($path === '/hits') {
                  $respond($Connection, 200, ['Content-Type' => 'application/json'], (string) json_encode(['hits' => $privateHits]));
               }
               else if ($path === '/.well-known/oauth-protected-resource/mcp') {
                  $respond($Connection, 200, ['Content-Type' => 'application/json'], (string) json_encode([
                     'resource' => "{$pubOrigin}/mcp",
                     'authorization_servers' => ["{$pubOrigin}/as"],
                  ]));
               }
               else if ($path === '/.well-known/oauth-authorization-server/as') {
                  $respond($Connection, 200, ['Content-Type' => 'application/json'], (string) json_encode([
                     'issuer' => "{$pubOrigin}/as",
                     'authorization_endpoint' => "{$pubOrigin}/as/authorize",
                     'token_endpoint' => "{$privOrigin}/private/token",
                     'registration_endpoint' => "{$privOrigin}/private/register",
                     'code_challenge_methods_supported' => ['S256'],
                  ]));
               }
               else {
                  $respond($Connection, 404, ['Content-Type' => 'text/plain'], 'Not Found');
               }
            }
            @fclose($Connection);
         }
      }
      if (in_array($PrivateServer, $Readable, true)) {
         $Connection = @stream_socket_accept($PrivateServer, 1);
         if ($Connection !== false) {
            $privateHits++;
            $readRequest($Connection);
            $respond($Connection, 200, ['Content-Type' => 'application/json'], '{"private":"reached"}');
            @fclose($Connection);
         }
      }
   }

   @fclose($PublicServer);
   @fclose($PrivateServer);
   exit(0);
}

// # Mode 1: Main OAuth 2.1 AS + Protected Resource HTTP server
$Server = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
if ($Server === false) {
   fwrite(STDERR, "server.php: {$message}\n");
   exit(1);
}
$name = (string) stream_socket_get_name($Server, false);
$port = (int) substr($name, strrpos($name, ':') + 1);
$origin = "http://127.0.0.1:{$port}";

fwrite(STDOUT, "{$port}\n");
fflush(STDOUT);
stream_set_blocking(STDIN, false);

// ! Stateful in-memory AS & RS state
$clients = [];
$codes = [];
$tokens = [];
$refreshes = [];
$refreshCount = 0;
$resourceBLeaks = 0;

// @@ Serve until stdin closes
while (true) {
   $Readable = [$Server, STDIN];
   $Writable = null;
   $Except = null;
   if (@stream_select($Readable, $Writable, $Except, 0, 50_000) === false) {
      continue;
   }
   if (in_array(STDIN, $Readable, true)) {
      $chunk = fread(STDIN, 1024);
      if ($chunk === '' && feof(STDIN)) {
         break;
      }
   }
   if (in_array($Server, $Readable, true) === false) {
      continue;
   }
   $Connection = @stream_socket_accept($Server, 1);
   if ($Connection === false) {
      continue;
   }

   $parsed = $readRequest($Connection);
   if ($parsed === null) {
      @fclose($Connection);
      continue;
   }
   [$method, $path, $query, $headers, $body] = $parsed;

   // # Security-harness endpoints (1.7)
   if ($path === '/redirect-to-internal') {
      $respond($Connection, 302, ['Location' => "http://internal.example.test:{$port}/secret"], '');
   }
   else if ($path === '/redirect-post' || $path === '/redirect-auth') {
      $respond($Connection, 302, ['Location' => "{$origin}/redirect-target"], '');
   }
   else if ($path === '/redirect-safe') {
      $respond($Connection, 302, ['Location' => '/redirect-target'], '');
   }
   else if ($path === '/redirect-userinfo') {
      $respond($Connection, 302, ['Location' => "http://user:pass@127.0.0.1:{$port}/redirect-target"], '');
   }
   else if ($path === '/redirect-opaque') {
      $respond($Connection, 302, ['Location' => 'https:keys'], '');
   }
   else if ($path === '/redirect-target') {
      $respond($Connection, 200, ['Content-Type' => 'application/json'], '{"status":"redirect-ok"}');
   }
   else if ($path === '/oversized') {
      $respond($Connection, 200, ['Content-Type' => 'application/json'], str_repeat('A', 256));
   }
   else if ($path === '/invalid-status-999') {
      @fwrite($Connection, "HTTP/1.1 999 Invalid\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
   }
   else if ($path === '/invalid-status-2000') {
      @fwrite($Connection, "HTTP/1.1 2000 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
   }
   else if ($path === '/sensitive-headers') {
      $respond($Connection, 200, [
         'Content-Type' => 'application/json',
         'Set-Cookie' => 'sid=SYNTH-LIVE-COOKIE; HttpOnly',
         'Location' => 'http://127.0.0.1/cb?code=SYNTH-LIVE-CODE&state=SYNTH-LIVE-STATE',
      ], '{"token":"SYNTH-LIVE-BODY"}');
   }
   else if ($path === '/.well-known/oauth-protected-resource/public-taint') {
      $respond($Connection, 200, ['Content-Type' => 'application/json'], (string) json_encode([
         'resource' => "http://public.example.test:{$port}/public-taint",
         'authorization_servers' => ["http://internal.example.test:{$port}/as"],
      ]));
   }

   // # RFC 9728 Protected Resource Metadata for Resource A — served ONLY at non-well-known `/meta/mcp-a.json`
   else if ($path === '/meta/mcp-a.json') {
      $respond($Connection, 200, ['Content-Type' => 'application/json'], (string) json_encode([
         'resource' => "{$origin}/mcp-a",
         'authorization_servers' => ["{$origin}/as"],
         'scopes_supported' => ['tools:read', 'tools:admin'],
         'resource_name' => 'Live MCP Resource A',
      ]));
   }

   // # RFC 8414 Compliant AS Metadata
   else if ($path === '/.well-known/oauth-authorization-server/as') {
      $respond($Connection, 200, ['Content-Type' => 'application/json'], (string) json_encode([
         'issuer' => "{$origin}/as",
         'authorization_endpoint' => "{$origin}/as/authorize",
         'token_endpoint' => "{$origin}/as/token",
         'registration_endpoint' => "{$origin}/as/register",
         'code_challenge_methods_supported' => ['S256'],
         'grant_types_supported' => ['authorization_code', 'refresh_token'],
         'response_types_supported' => ['code'],
         'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic'],
         'authorization_response_iss_parameter_supported' => true,
      ]));
   }

   // # Non-compliant AS advertising only `plain` (omitting `S256`)
   else if ($path === '/.well-known/oauth-authorization-server/as-no-s256') {
      $respond($Connection, 200, ['Content-Type' => 'application/json'], (string) json_encode([
         'issuer' => "{$origin}/as-no-s256",
         'authorization_endpoint' => "{$origin}/as-no-s256/authorize",
         'token_endpoint' => "{$origin}/as-no-s256/token",
         'code_challenge_methods_supported' => ['plain'],
      ]));
   }

   // # Non-compliant AS omitting `code_challenge_methods_supported` altogether
   else if ($path === '/.well-known/oauth-authorization-server/as-omit-pkce') {
      $respond($Connection, 200, ['Content-Type' => 'application/json'], (string) json_encode([
         'issuer' => "{$origin}/as-omit-pkce",
         'authorization_endpoint' => "{$origin}/as-omit-pkce/authorize",
         'token_endpoint' => "{$origin}/as-omit-pkce/token",
      ]));
   }

   // # Non-compliant AS returning mismatched `issuer` in RFC 8414 metadata
   else if ($path === '/.well-known/oauth-authorization-server/as-meta-bad-iss') {
      $respond($Connection, 200, ['Content-Type' => 'application/json'], (string) json_encode([
         'issuer' => "{$origin}/other-issuer",
         'authorization_endpoint' => "{$origin}/as-meta-bad-iss/authorize",
         'token_endpoint' => "{$origin}/as-meta-bad-iss/token",
         'code_challenge_methods_supported' => ['S256'],
      ]));
   }

   // # Bad-issuer AS (advertises valid metadata with iss support, but returns wrong iss on callback)
   else if ($path === '/.well-known/oauth-authorization-server/as-bad-iss') {
      $respond($Connection, 200, ['Content-Type' => 'application/json'], (string) json_encode([
         'issuer' => "{$origin}/as-bad-iss",
         'authorization_endpoint' => "{$origin}/as-bad-iss/authorize",
         'token_endpoint' => "{$origin}/as-bad-iss/token",
         'code_challenge_methods_supported' => ['S256'],
         'authorization_response_iss_parameter_supported' => true,
      ]));
   }

   // # RFC 7591 Dynamic Client Registration
   else if ($path === '/as/register' && $method === 'POST') {
      $req = json_decode($body, true);
      $id = 'dyn-' . bin2hex(random_bytes(4));
      $authMethod = is_array($req) && is_string($req['token_endpoint_auth_method'] ?? null)
         ? $req['token_endpoint_auth_method']
         : 'none';
      $secret = $authMethod === 'none' ? null : 'sec-' . bin2hex(random_bytes(8));
      $redirects = is_array($req['redirect_uris'] ?? null) ? $req['redirect_uris'] : [];
      $clients[$id] = [
         'secret' => $secret,
         'auth' => $authMethod,
         'redirects' => $redirects,
      ];
      $out = [
         'client_id' => $id,
         'redirect_uris' => $redirects,
         'token_endpoint_auth_method' => $authMethod,
         'client_id_issued_at' => time(),
      ];
      if ($secret !== null) {
         $out['client_secret'] = $secret;
         $out['client_secret_expires_at'] = 0;
      }
      $respond($Connection, 201, ['Content-Type' => 'application/json'], (string) json_encode($out));
   }

   // # Authorization endpoint (simulates user approval -> 302 callback with code, state, iss)
   else if ($path === '/as/authorize' && $method === 'GET') {
      $cid = (string) ($query['client_id'] ?? '');
      $redirect = (string) ($query['redirect_uri'] ?? '');
      $challenge = (string) ($query['code_challenge'] ?? '');
      $challengeMethod = (string) ($query['code_challenge_method'] ?? '');
      $state = (string) ($query['state'] ?? '');
      $resource = (string) ($query['resource'] ?? '');
      $scope = (string) ($query['scope'] ?? '');

      if (isset($clients[$cid]) === false || $challengeMethod !== 'S256' || $challenge === '') {
         $respond($Connection, 400, ['Content-Type' => 'application/json'], '{"error":"invalid_request"}');
      }
      else {
         $authCode = 'code-' . bin2hex(random_bytes(6));
         $codes[$authCode] = [
            'client_id' => $cid,
            'redirect_uri' => $redirect,
            'challenge' => $challenge,
            'resource' => $resource,
            'scope' => $scope,
         ];
         $sep = str_contains($redirect, '?') ? '&' : '?';
         $loc = $redirect . $sep . http_build_query([
            'code' => $authCode,
            'state' => $state,
            'iss' => "{$origin}/as",
         ], '', '&', PHP_QUERY_RFC3986);
         $respond($Connection, 302, ['Location' => $loc], '');
      }
   }

   // # Bad-issuer authorize endpoint (emits wrong `iss`)
   else if ($path === '/as-bad-iss/authorize' && $method === 'GET') {
      $redirect = (string) ($query['redirect_uri'] ?? '');
      $state = (string) ($query['state'] ?? '');
      $sep = str_contains($redirect, '?') ? '&' : '?';
      $loc = $redirect . $sep . http_build_query([
         'code' => 'bad-iss-code',
         'state' => $state,
         'iss' => "{$origin}/wrong-issuer",
      ], '', '&', PHP_QUERY_RFC3986);
      $respond($Connection, 302, ['Location' => $loc], '');
   }

   // # Token endpoint (authorization_code with real PKCE S256 verification + refresh_token)
   else if ($path === '/as/token' && $method === 'POST') {
      $form = [];
      parse_str($body, $form);
      $grantType = (string) ($form['grant_type'] ?? '');
      $cid = (string) ($form['client_id'] ?? '');
      $secret = null;
      if (isset($headers['authorization']) && str_starts_with($headers['authorization'], 'Basic ')) {
         $decodedBasic = base64_decode(substr($headers['authorization'], 6), true);
         if (is_string($decodedBasic) && str_contains($decodedBasic, ':')) {
            [$rawId, $rawSec] = explode(':', $decodedBasic, 2);
            $cid = urldecode($rawId);
            $secret = urldecode($rawSec);
         }
      }

      if (isset($clients[$cid]) === false) {
         $respond($Connection, 401, ['Content-Type' => 'application/json'], '{"error":"invalid_client"}');
      }
      else if ($clients[$cid]['secret'] !== null && $clients[$cid]['secret'] !== $secret) {
         $respond($Connection, 401, ['Content-Type' => 'application/json'], '{"error":"invalid_client"}');
      }
      else if ($grantType === 'authorization_code') {
         $authCode = (string) ($form['code'] ?? '');
         $verifier = (string) ($form['code_verifier'] ?? '');
         $redirect = (string) ($form['redirect_uri'] ?? '');
         $resource = (string) ($form['resource'] ?? '');
         $record = $codes[$authCode] ?? null;
         unset($codes[$authCode]);
         $derived = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

         if (
            $record === null
            || $record['client_id'] !== $cid
            || $record['redirect_uri'] !== $redirect
            || $record['resource'] !== $resource
            || hash_equals($record['challenge'], $derived) === false
         ) {
            $respond($Connection, 400, ['Content-Type' => 'application/json'], '{"error":"invalid_grant","error_description":"PKCE or code mismatch"}');
         }
         else {
            $access = 'at-' . bin2hex(random_bytes(8));
            $refresh = 'rt-' . bin2hex(random_bytes(8));
            $scopes = $record['scope'] === '' ? [] : explode(' ', $record['scope']);
            $tokens[$access] = ['resource' => $resource, 'scopes' => $scopes];
            $refreshes[$refresh] = ['client_id' => $cid, 'resource' => $resource, 'scopes' => $scopes];
            $respond($Connection, 200, ['Content-Type' => 'application/json'], (string) json_encode([
               'access_token' => $access,
               'token_type' => 'Bearer',
               'expires_in' => 60,
               'refresh_token' => $refresh,
               'scope' => $record['scope'],
            ]));
         }
      }
      else if ($grantType === 'refresh_token') {
         $rt = (string) ($form['refresh_token'] ?? '');
         $resource = (string) ($form['resource'] ?? '');
         $record = $refreshes[$rt] ?? null;
         if ($record === null || $record['client_id'] !== $cid || $record['resource'] !== $resource) {
            $respond($Connection, 400, ['Content-Type' => 'application/json'], '{"error":"invalid_grant"}');
         }
         else {
            $refreshCount++;
            $access = 'at-ref-' . $refreshCount . '-' . bin2hex(random_bytes(6));
            $tokens[$access] = ['resource' => $resource, 'scopes' => $record['scopes']];
            $payload = [
               'access_token' => $access,
               'token_type' => 'Bearer',
               'expires_in' => 60,
               'scope' => implode(' ', $record['scopes']),
            ];
            // # First refresh omits refresh_token (tests preservation); second rotates!
            if ($refreshCount >= 2) {
               $newRefresh = 'rt-rot-' . $refreshCount . '-' . bin2hex(random_bytes(6));
               unset($refreshes[$rt]);
               $refreshes[$newRefresh] = $record;
               $payload['refresh_token'] = $newRefresh;
            }
            $respond($Connection, 200, ['Content-Type' => 'application/json'], (string) json_encode($payload));
         }
      }
      else {
         $respond($Connection, 400, ['Content-Type' => 'application/json'], '{"error":"unsupported_grant_type"}');
      }
   }

   // # Protected Resource A (`/mcp-a`) — requires Bearer bound to resource A (GET or MCP JSON-RPC POST)
   else if ($path === '/mcp-a') {
      $auth = $headers['authorization'] ?? '';
      $bearer = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : '';
      $meta = $tokens[$bearer] ?? null;
      if ($meta === null || $meta['resource'] !== "{$origin}/mcp-a") {
         $respond($Connection, 401, [
            'WWW-Authenticate' => "Bearer error=\"invalid_token\", resource_metadata=\"{$origin}/meta/mcp-a.json\"",
            'Content-Type' => 'application/json',
         ], '{"error":"unauthorized"}');
      }
      else if ($method === 'POST') {
         $RPC = json_decode($body, true);
         $id = is_array($RPC) ? ($RPC['id'] ?? 1) : 1;
         $rpcMethod = is_array($RPC) ? (string) ($RPC['method'] ?? '') : '';
         if ($rpcMethod === 'server/discover') {
            $result = [
               'supportedVersions' => ['2026-07-28'],
               'serverInfo' => ['name' => 'OAuthMCP', 'version' => '1.0.0'],
               'capabilities' => ['tools' => (object) []],
            ];
         }
         else {
            $result = [
               'content' => [['type' => 'text', 'text' => 'pong']],
               'structuredContent' => [
                  'token' => $bearer,
                  'resource' => $meta['resource'],
                  'scopes' => $meta['scopes'],
               ],
            ];
         }
         $respond($Connection, 200, ['Content-Type' => 'application/json'], (string) json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
         ]));
      }
      else {
         $respond($Connection, 200, ['Content-Type' => 'application/json'], (string) json_encode([
            'ok' => true,
            'resource' => $meta['resource'],
            'scopes' => $meta['scopes'],
            'token' => $bearer,
         ]));
      }
   }

   // # Protected Resource A admin endpoint (`/mcp-a/admin`) — requires `tools:admin` (403 insufficient_scope step-up)
   else if ($path === '/mcp-a/admin') {
      $auth = $headers['authorization'] ?? '';
      $bearer = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : '';
      $meta = $tokens[$bearer] ?? null;
      if ($meta === null || $meta['resource'] !== "{$origin}/mcp-a") {
         $respond($Connection, 401, [
            'WWW-Authenticate' => "Bearer resource_metadata=\"{$origin}/meta/mcp-a.json\"",
         ], '');
      }
      else if (in_array('tools:admin', $meta['scopes'], true) === false) {
         $respond($Connection, 403, [
            'WWW-Authenticate' => 'Bearer error="insufficient_scope", scope="tools:admin"',
         ], '{"error":"insufficient_scope"}');
      }
      else {
         $respond($Connection, 200, ['Content-Type' => 'application/json'], '{"admin":true}');
      }
   }

   // # Protected Resource B (`/mcp-b`) — records whether any Authorization header leaked
   else if ($path === '/mcp-b') {
      if (isset($headers['authorization'])) {
         $resourceBLeaks++;
      }
      $respond($Connection, 401, ['Content-Type' => 'application/json'], (string) json_encode([
         'leaks' => $resourceBLeaks,
         'saw_auth' => isset($headers['authorization']),
      ]));
   }

   else {
      $respond($Connection, 404, ['Content-Type' => 'text/plain'], 'Not Found');
   }

   @fclose($Connection);
}
