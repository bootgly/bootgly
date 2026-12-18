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


use const PHP_BINARY;
use function assert;
use function fclose;
use function feof;
use function fread;
use function hrtime;
use function intdiv;
use function is_resource;
use function is_string;
use function json_decode;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function str_contains;
use function stream_select;
use function stream_set_blocking;
use function trim;
use function usleep;

use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Security\OAuth;
use Bootgly\API\Security\OAuth\Client;
use Bootgly\API\Security\OAuth\Failure;
use Bootgly\API\Security\OAuth\Failure\Kinds;
use Bootgly\API\Security\OAuth\Remote;
use Bootgly\API\Security\OAuth\Remote\Request;
use Bootgly\API\Security\OAuth\Stores\Memory;


return new Test(
   description: 'Live E2E OAuth 2.1 flow against an independent HTTP authorization server & protected resource',
   test: function () {
      $Process = false;
      $pipes = [];
      try {
         $Process = proc_open([PHP_BINARY, __DIR__ . '/server.php'], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'w'],
         ], $pipes);
         $port = 0;
         if (is_resource($Process)) {
            stream_set_blocking($pipes[1], false);
            $line = '';
            $readDeadline = hrtime(true) + 5_000_000_000;
            while (hrtime(true) < $readDeadline && str_contains($line, "\n") === false) {
               $remaining = $readDeadline - hrtime(true);
               if ($remaining <= 0) {
                  break;
               }
               $Read = [$pipes[1]];
               $Write = null;
               $Except = null;
               $ready = @stream_select($Read, $Write, $Except, intdiv($remaining, 1_000_000_000), intdiv($remaining % 1_000_000_000, 1_000));
               if ($ready === false || $ready === 0) {
                  break;
               }
               $chunk = @fread($pipes[1], 1024);
               if (is_string($chunk) && $chunk !== '') {
                  $line .= $chunk;
               }
               else if (feof($pipes[1])) {
                  break;
               }
            }
            $port = (int) trim($line);
         }

         yield assert(
            assertion: is_resource($Process) && $port > 0,
            description: 'Independent OAuth 2.1 authorization & resource server booted on loopback'
         );
         if ($port < 1) {
            return;
         }

         $origin = "http://127.0.0.1:{$port}";
         $resourceA = "{$origin}/mcp-a";
         $resourceB = "{$origin}/mcp-b";
         $redirect = 'http://127.0.0.1:9999/callback';

         $Clock = new Clock(1_700_000_000);
         $Store = new Memory(insecure: true);
         $Remote = new Remote(insecure: true, private: true);
         $OAuth = new OAuth(Store: $Store, Remote: $Remote, Clock: $Clock, leeway: 15);

         // @ 1. Unauthenticated hit to Resource A returns live 401 with WWW-Authenticate resource_metadata (non-well-known URL)
         $Initial = $Remote->send(new Request('GET', $resourceA));
         $challengeHeader = $Initial->read('WWW-Authenticate');
         $withoutChallengeFailed = false;
         try {
            $OAuth->discover($resourceA);
         }
         catch (Failure $Failure) {
            $withoutChallengeFailed = $Failure->kind === Kinds::Discovery && $Failure->status === 404;
         }
         yield assert(
            assertion: $Initial->status === 401
               && $challengeHeader !== null
               && $withoutChallengeFailed,
            description: 'Receives live 401 WWW-Authenticate resource_metadata challenge and proves well-known fallback alone returns 404'
         );

         // @ 2. Discover RFC 9728 + RFC 8414 metadata driven genuinely by the live 401 challenge
         $Metadata = $OAuth->discover($resourceA, $challengeHeader);
         yield assert(
            assertion: $Metadata->Resource->resource === $resourceA
               && $Metadata->Server->issuer === "{$origin}/as"
               && $Metadata->Server->issuerResponse === true,
            description: 'Completes live RFC 9728 and RFC 8414 discovery from 401 challenge resource_metadata'
         );

         // @ 3. Dynamic Client Registration (RFC 7591) against live /as/register
         $Client = $OAuth->register($Metadata, redirects: [$redirect], name: 'Bootgly Live E2E');
         yield assert(
            assertion: $Client->id !== '' && $Client->authentication === 'none',
            description: 'Completes live RFC 7591 dynamic client registration'
         );

         // @ 4. Authorization code + PKCE S256 + RFC 8707 resource + RFC 9207 iss exchange
         $Authorization = $OAuth->authorize($Metadata, $Client, $redirect, $resourceA, scopes: ['tools:read']);
         $AuthorizeResponse = $Remote->send(new Request('GET', $Authorization->URI, follow: false));
         $callbackURL = $AuthorizeResponse->read('Location');
         yield assert(
            assertion: $AuthorizeResponse->status === 302 && $callbackURL !== null,
            description: 'Live authorization server issues 302 redirect callback with code, state and iss'
         );

         $Grant = $OAuth->exchange($Metadata, $Client, $Authorization, (string) $callbackURL);
         yield assert(
            assertion: $Grant->access !== ''
               && $Grant->refresh !== null
               && $Grant->resource === $resourceA
               && $Grant->issuer === "{$origin}/as",
            description: 'Live token endpoint verifies PKCE S256 and issues resource-bound Bearer grant'
         );

         // @ 5. Authenticated request using bound hook succeeds (200 OK)
         $HookA = $OAuth->bind($resourceA, $Metadata, $Client);
         $access1 = $HookA();
         $ProtectedOk = $Remote->send(new Request('GET', $resourceA, headers: [
            'Authorization' => "Bearer {$access1}",
         ]));
         $payloadOk = json_decode($ProtectedOk->body, true);
         yield assert(
            assertion: $ProtectedOk->status === 200
               && ($payloadOk['ok'] ?? false) === true
               && ($payloadOk['scopes'] ?? []) === ['tools:read'],
            description: 'Live protected resource accepts Bearer token issued for Resource A'
         );

         // @ 6. Step-up on live 403 insufficient_scope -> upgrades scopes -> admin endpoint returns 200 OK
         $AdminDenied = $Remote->send(new Request('GET', "{$resourceA}/admin", headers: [
            'Authorization' => "Bearer {$access1}",
         ]));
         $stepUpChallenge = $AdminDenied->read('WWW-Authenticate');
         $StepUpAuth = $OAuth->upgrade((string) $stepUpChallenge, $Metadata, $Client, $redirect, $resourceA);
         $StepUpRedirect = $Remote->send(new Request('GET', $StepUpAuth->URI, follow: false));
         $UpgradedGrant = $OAuth->exchange($Metadata, $Client, $StepUpAuth, (string) $StepUpRedirect->read('Location'));
         $AdminOk = $Remote->send(new Request('GET', "{$resourceA}/admin", headers: [
            'Authorization' => "Bearer {$UpgradedGrant->access}",
         ]));
         yield assert(
            assertion: $AdminDenied->status === 403
               && $UpgradedGrant->scopes === ['tools:read', 'tools:admin']
               && $AdminOk->status === 200,
            description: 'Completes live 403 insufficient_scope step-up authorization and accesses admin endpoint'
         );

         // @ 7. Refresh #1 (server omits refresh_token -> preserves original) & Refresh #2 (server rotates)
         $originalRefresh = $UpgradedGrant->refresh;
         $Clock->advance(50); // 10s left (<= 15s leeway) -> proactive refresh #1
         $refreshedAccess1 = $HookA();
         $StoredAfter1 = $Store->load($resourceA);
         $Clock->advance(50); // proactive refresh #2 -> rotates refresh_token
         $refreshedAccess2 = $HookA();
         $StoredAfter2 = $Store->load($resourceA);
         $RefreshedCall = $Remote->send(new Request('GET', $resourceA, headers: [
            'Authorization' => "Bearer {$refreshedAccess2}",
         ]));
         yield assert(
            assertion: $refreshedAccess1 !== null
               && $refreshedAccess1 !== $UpgradedGrant->access
               && $StoredAfter1 !== null
               && $StoredAfter1->refresh === $originalRefresh
               && $refreshedAccess2 !== null
               && $refreshedAccess2 !== $refreshedAccess1
               && $StoredAfter2 !== null
               && $StoredAfter2->refresh !== null
               && $StoredAfter2->refresh !== $originalRefresh
               && $RefreshedCall->status === 200,
            description: 'Completes live token refreshes preserving non-rotated refresh token and rotating when issued'
         );

         // @ 8. Live refusals: plain-only AS, omitted-PKCE AS, RFC 8414 metadata issuer mismatch, and RFC 9207 callback iss mismatch
         $noS256Refused = false;
         try {
            $OAuth->describe("{$origin}/as-no-s256");
         }
         catch (Failure $Failure) {
            $noS256Refused = $Failure->kind === Kinds::Discovery && $Failure->status === 0;
         }

         $omitPKCERefused = false;
         try {
            $OAuth->describe("{$origin}/as-omit-pkce");
         }
         catch (Failure $Failure) {
            $omitPKCERefused = $Failure->kind === Kinds::Discovery && $Failure->status === 0;
         }

         $metaBadIssRefused = false;
         try {
            $OAuth->describe("{$origin}/as-meta-bad-iss");
         }
         catch (Failure $Failure) {
            $metaBadIssRefused = $Failure->kind === Kinds::Discovery && $Failure->status === 0;
         }

         $BadIssServer = $OAuth->describe("{$origin}/as-bad-iss");
         $BadIssAuth = $OAuth->authorize($BadIssServer, new Client('c1', redirects: [$redirect]), $redirect, $resourceA);
         $BadIssRedirect = $Remote->send(new Request('GET', $BadIssAuth->URI, follow: false));
         $badIssRefused = false;
         try {
            $OAuth->exchange($BadIssServer, new Client('c1', redirects: [$redirect]), $BadIssAuth, (string) $BadIssRedirect->read('Location'));
         }
         catch (Failure $Failure) {
            $badIssRefused = $Failure->kind === Kinds::Authorization;
         }

         // @ 9. Cross-resource isolation: hook for Resource B returns null -> zero token sent to Resource B
         $HookB = $OAuth->bind($resourceB, $Metadata, $Client);
         $tokenForB = $HookB();
         $headersB = $tokenForB === null ? [] : ['Authorization' => "Bearer {$tokenForB}"];
         $ResponseB = $Remote->send(new Request('GET', $resourceB, headers: $headersB));
         $payloadB = json_decode($ResponseB->body, true);
         yield assert(
            assertion: $noS256Refused
               && $omitPKCERefused
               && $metaBadIssRefused
               && $badIssRefused
               && $tokenForB === null
               && ($payloadB['saw_auth'] ?? true) === false
               && ($payloadB['leaks'] ?? -1) === 0,
            description: 'Refuses live no-S256/omitted-PKCE AS, RFC 8414 issuer mismatch, RFC 9207 callback iss mismatch, and never sends Resource A token to Resource B'
         );
      }
      finally {
         foreach ($pipes as $Pipe) {
            if (is_resource($Pipe)) {
               @fclose($Pipe);
            }
         }
         if (is_resource($Process)) {
            $deadline = hrtime(true) + 1_000_000_000;
            while (hrtime(true) < $deadline) {
               if (proc_get_status($Process)['running'] === false) {
                  break;
               }
               usleep(10_000);
            }
            if (proc_get_status($Process)['running']) {
               @proc_terminate($Process, 9);
            }
            @proc_close($Process);
         }
      }
   }
);
