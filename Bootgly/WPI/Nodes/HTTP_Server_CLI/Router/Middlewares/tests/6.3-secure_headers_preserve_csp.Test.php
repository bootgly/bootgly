<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Type;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\SecureHeaders;


return new Test(
   description: 'SecureHeaders preserves a valid non-empty ASCII handler-set Content-Security-Policy across process() and seal()',
   test: new Assertions(Case: function (): Generator {
      // ! Shared fixtures
      $createMocks = require __DIR__ . '/0.mock.php';
      $defaultPolicy = "default-src 'self'";
      $fallbackPolicy = "default-src 'self'; img-src 'self' data:";
      $sandboxPolicy = "sandbox allow-scripts; default-src 'none'; frame-ancestors 'self'";
      $altPolicy = "default-src 'none'; style-src 'unsafe-inline'";
      $presetPolicy = "default-src 'self'; object-src 'none'";
      $countCspLines = static function (Response $Response): int {
         $Response->Header->build();

         return (int) preg_match_all('/^content-security-policy:/im', $Response->Header->raw);
      };

      // @ 1. Mock sync process(): handler sets Content-Security-Policy via set()
      [$Request, $Response] = $createMocks();
      $SecureHeaders = new SecureHeaders;
      $Result = $SecureHeaders->process($Request, $Response, static function (object $Request, object $Response) use ($sandboxPolicy): object {
         $Response->Header->set('Content-Security-Policy', $sandboxPolicy); // @phpstan-ignore-line

         return $Response;
      });
      yield new Assertion(
         description: 'Mock process() preserves handler set() CSP while stamping all other 6 security headers',
      )
         ->expect([
            $Result->Header->get('Content-Security-Policy'),
            $Result->Header->get('X-Content-Type-Options'),
            $Result->Header->get('X-Frame-Options'),
            $Result->Header->get('X-XSS-Protection'),
            $Result->Header->get('Referrer-Policy'),
            $Result->Header->get('Permissions-Policy'),
            $Result->Header->get('Strict-Transport-Security'),
         ])
         ->to->be([
            $sandboxPolicy,
            'nosniff',
            'SAMEORIGIN',
            '1; mode=block',
            'strict-origin-when-cross-origin',
            'camera=(), microphone=(), geolocation=()',
            'max-age=31536000; includeSubDomains',
         ])
         ->assert();

      // @ 2. Mock sync process() with hsts: false preserves CSP and omits HSTS
      [$Request, $Response] = $createMocks();
      $NoHsts = new SecureHeaders(hsts: false);
      $Result = $NoHsts->process($Request, $Response, static function (object $Request, object $Response) use ($sandboxPolicy): object {
         $Response->Header->set('Content-Security-Policy', $sandboxPolicy); // @phpstan-ignore-line

         return $Response;
      });
      yield new Assertion(
         description: 'Mock process() with hsts: false preserves CSP and stamps the other 5 headers',
      )
         ->expect([
            $Result->Header->get('Content-Security-Policy'),
            $Result->Header->get('X-Content-Type-Options'),
            $Result->Header->get('X-Frame-Options'),
            $Result->Header->get('X-XSS-Protection'),
            $Result->Header->get('Referrer-Policy'),
            $Result->Header->get('Permissions-Policy'),
         ])
         ->to->be([
            $sandboxPolicy,
            'nosniff',
            'SAMEORIGIN',
            '1; mode=block',
            'strict-origin-when-cross-origin',
            'camera=(), microphone=(), geolocation=()',
         ])
         ->assert();

      yield new Assertion(
         description: 'Mock process() with hsts: false leaves Strict-Transport-Security null',
      )
         ->expect($Result->Header->get('Strict-Transport-Security'))
         ->to->be(Type::Null)
         ->assert();

      // @ 3. Mock sync process(): lowercase set(), mixed-case append(), __invoke(headers:), and case-colliding prepared keys
      [$Request, $Response] = $createMocks();
      $Result = $SecureHeaders->process($Request, $Response, static function (object $Request, object $Response) use ($sandboxPolicy): object {
         $Response->Header->set('content-security-policy', $sandboxPolicy); // @phpstan-ignore-line

         return $Response;
      });
      yield new Assertion(
         description: 'Mock process() preserves lowercase content-security-policy set by handler',
      )
         ->expect($Result->Header->get('Content-Security-Policy'))
         ->to->be($sandboxPolicy)
         ->assert();

      [$Request, $Response] = $createMocks();
      $Result = $SecureHeaders->process($Request, $Response, static function (object $Request, object $Response): object {
         $Response->Header->append('content-security-policy', "default-src 'none'"); // @phpstan-ignore-line
         $Response->Header->append('Content-Security-Policy', "frame-ancestors 'self'", '; '); // @phpstan-ignore-line

         return $Response;
      });
      yield new Assertion(
         description: 'Mock process() preserves mixed-case append() CSP without duplicating slots',
      )
         ->expect([
            $Result->Header->get('Content-Security-Policy'),
            $Result->Header->get('content-security-policy'),
         ])
         ->to->be([
            "default-src 'none'; frame-ancestors 'self'",
            "default-src 'none'; frame-ancestors 'self'",
         ])
         ->assert();

      [$Request, $Response] = $createMocks();
      $Result = $SecureHeaders->process($Request, $Response, static function (object $Request, object $Response) use ($sandboxPolicy): object {
         return $Response(headers: ['Content-Security-Policy' => $sandboxPolicy], body: 'ok');
      });
      yield new Assertion(
         description: 'Mock process() preserves CSP set through __invoke(headers:) / prepare()',
      )
         ->expect([
            $Result->Header->get('Content-Security-Policy'),
            $Result->Header->get('X-Frame-Options'),
         ])
         ->to->be([
            $sandboxPolicy,
            'SAMEORIGIN',
         ])
         ->assert();

      [$Request, $Response] = $createMocks();
      $Result = $SecureHeaders->process($Request, $Response, static function (object $Request, object $Response) use ($sandboxPolicy): object {
         return $Response(headers: [
            'content-security-policy' => $sandboxPolicy,
            'Content-Security-Policy' => '',
         ]);
      });
      yield new Assertion(
         description: 'Mock get() preserves insertion-order precedence on case-colliding prepared keys matching real Header',
      )
         ->expect($Result->Header->get('Content-Security-Policy'))
         ->to->be($sandboxPolicy)
         ->assert();

      // @ 4. Mock sync process(): empty, whitespace-only (including lowercase), and non-ASCII CSP fall back to configured policy
      $Configured = new SecureHeaders(contentSecurityPolicy: $fallbackPolicy);
      [$Request, $Response] = $createMocks();
      $EmptyResult = $Configured->process($Request, $Response, static function (object $Request, object $Response): object {
         $Response->Header->set('Content-Security-Policy', ''); // @phpstan-ignore-line

         return $Response;
      });
      [$Request, $Response] = $createMocks();
      $WsLowerResult = $Configured->process($Request, $Response, static function (object $Request, object $Response): object {
         $Response->Header->set('content-security-policy', "  \t  "); // @phpstan-ignore-line

         return $Response;
      });
      [$Request, $Response] = $createMocks();
      $NbspResult = $Configured->process($Request, $Response, static function (object $Request, object $Response): object {
         $Response->Header->set('Content-Security-Policy', "\xC2\xA0"); // @phpstan-ignore-line

         return $Response;
      });
      [$Request, $Response] = $createMocks();
      $NlResult = $Configured->process($Request, $Response, static function (object $Request, object $Response): object {
         $Response->Header->set('Content-Security-Policy', "default-src 'none'\n"); // @phpstan-ignore-line

         return $Response;
      });
      [$Request, $Response] = $createMocks();
      $NulResult = $Configured->process($Request, $Response, static function (object $Request, object $Response): object {
         $Response->Header->set('Content-Security-Policy', "default-src 'none'\x00"); // @phpstan-ignore-line

         return $Response;
      });
      yield new Assertion(
         description: 'Mock process() replaces empty, lowercase whitespace-only, control-byte, and non-ASCII CSP with configured fallback',
      )
         ->expect([
            $EmptyResult->Header->get('Content-Security-Policy'),
            $WsLowerResult->Header->get('Content-Security-Policy'),
            $WsLowerResult->Header->get('content-security-policy'),
            $NbspResult->Header->get('Content-Security-Policy'),
            $NlResult->Header->get('Content-Security-Policy'),
            $NulResult->Header->get('Content-Security-Policy'),
         ])
         ->to->be([
            $fallbackPolicy,
            $fallbackPolicy,
            $fallbackPolicy,
            $fallbackPolicy,
            $fallbackPolicy,
            $fallbackPolicy,
         ])
         ->assert();

      // @ 5. Real Response sync process(): Header->set('Content-Security-Policy', ...) + wire check
      $RealRequest = new Request;
      $RealResponse = new Response;
      $SecureHeaders->process($RealRequest, $RealResponse, static function (object $Request, object $Response) use ($sandboxPolicy): object {
         /** @var Response $Response */
         $Response->Header->set('Content-Security-Policy', $sandboxPolicy);

         return $Response;
      });
      $cspCount = $countCspLines($RealResponse);
      yield new Assertion(
         description: 'Real Response process() preserves set() CSP with 1 wire line and all other 6 headers',
      )
         ->expect([
            $RealResponse->Header->get('Content-Security-Policy'),
            $cspCount,
            str_contains($RealResponse->Header->raw, "Content-Security-Policy: {$sandboxPolicy}"),
            $RealResponse->Header->get('X-Content-Type-Options'),
            $RealResponse->Header->get('X-Frame-Options'),
            $RealResponse->Header->get('X-XSS-Protection'),
            $RealResponse->Header->get('Referrer-Policy'),
            $RealResponse->Header->get('Permissions-Policy'),
            $RealResponse->Header->get('Strict-Transport-Security'),
         ])
         ->to->be([
            $sandboxPolicy,
            1,
            true,
            'nosniff',
            'SAMEORIGIN',
            '1; mode=block',
            'strict-origin-when-cross-origin',
            'camera=(), microphone=(), geolocation=()',
            'max-age=31536000; includeSubDomains',
         ])
         ->assert();

      // @ 6. Real Response sync process(): lowercase set('content-security-policy', ...) -> zero duplicate on wire
      $RealResponse = new Response;
      $SecureHeaders->process($RealRequest, $RealResponse, static function (object $Request, object $Response) use ($sandboxPolicy): object {
         /** @var Response $Response */
         $Response->Header->set('content-security-policy', $sandboxPolicy);

         return $Response;
      });
      $cspCount = $countCspLines($RealResponse);
      yield new Assertion(
         description: 'Real Response process() preserves lowercase content-security-policy with zero duplicates on wire',
      )
         ->expect([
            $RealResponse->Header->get('Content-Security-Policy'),
            $cspCount,
            str_contains($RealResponse->Header->raw, "content-security-policy: {$sandboxPolicy}"),
            $RealResponse->Header->get('X-Frame-Options'),
         ])
         ->to->be([
            $sandboxPolicy,
            1,
            true,
            'SAMEORIGIN',
         ])
         ->assert();

      // @ 7. Real Response sync process(): $Response(headers: ['Content-Security-Policy' => ...]) (prepare())
      $RealResponse = new Response;
      $SecureHeaders->process($RealRequest, $RealResponse, static function (object $Request, object $Response) use ($sandboxPolicy): object {
         /** @var Response $Response */
         return $Response(headers: ['Content-Security-Policy' => $sandboxPolicy], body: 'sandboxed');
      });
      $cspCount = $countCspLines($RealResponse);
      yield new Assertion(
         description: 'Real Response process() preserves CSP from __invoke(headers:) / prepare() with 1 wire line',
      )
         ->expect([
            $RealResponse->Header->get('Content-Security-Policy'),
            $cspCount,
            str_contains($RealResponse->Header->raw, "Content-Security-Policy: {$sandboxPolicy}"),
            $RealResponse->Header->get('X-Content-Type-Options'),
         ])
         ->to->be([
            $sandboxPolicy,
            1,
            true,
            'nosniff',
         ])
         ->assert();

      // @ 8. Real Response sync process(): Header->append() and Header->queue()
      $RealResponse = new Response;
      $SecureHeaders->process($RealRequest, $RealResponse, static function (object $Request, object $Response): object {
         /** @var Response $Response */
         $Response->Header->append('Content-Security-Policy', "default-src 'none'");
         $Response->Header->append('Content-Security-Policy', "frame-ancestors 'self'", '; ');

         return $Response;
      });
      $appendCount = $countCspLines($RealResponse);
      $appendValue = $RealResponse->Header->get('Content-Security-Policy');
      $appendWireOk = str_contains(
         $RealResponse->Header->raw,
         "Content-Security-Policy: default-src 'none'; frame-ancestors 'self'"
      );

      $QueuedResponse = new Response;
      $SecureHeaders->process($RealRequest, $QueuedResponse, static function (object $Request, object $Response) use ($sandboxPolicy): object {
         /** @var Response $Response */
         $Response->Header->queue('Content-Security-Policy', $sandboxPolicy);

         return $Response;
      });
      $queueCount = $countCspLines($QueuedResponse);
      $queueValue = $QueuedResponse->Header->get('Content-Security-Policy');
      $queueWireOk = str_contains($QueuedResponse->Header->raw, "Content-Security-Policy: {$sandboxPolicy}");

      yield new Assertion(
         description: 'Real Response process() preserves CSP set via Header->append() and Header->queue() with 1 wire line each',
      )
         ->expect([
            $appendValue,
            $appendCount,
            $appendWireOk,
            $queueValue,
            $queueCount,
            $queueWireOk,
            $QueuedResponse->Header->get('X-Content-Type-Options'),
         ])
         ->to->be([
            "default-src 'none'; frame-ancestors 'self'",
            1,
            true,
            $sandboxPolicy,
            1,
            true,
            'nosniff',
         ])
         ->assert();

      // @ 9. Deferred seal(): preserves handler-set CSP via set(), lowercase set(), __invoke(headers:), append(), and queue()
      $SealSet = new Response;
      $SealSet->Header->set('Content-Security-Policy', $sandboxPolicy);
      $SecureHeaders->seal($RealRequest, $SealSet);
      $sealSetCount = $countCspLines($SealSet);

      $SealLower = new Response;
      $SealLower->Header->set('content-security-policy', $altPolicy);
      $SecureHeaders->seal($RealRequest, $SealLower);
      $sealLowerCount = $countCspLines($SealLower);

      $SealPrepared = new Response;
      $SealPrepared(headers: ['Content-Security-Policy' => $sandboxPolicy], body: 'deferred');
      $SecureHeaders->seal($RealRequest, $SealPrepared);
      $sealPreparedCount = $countCspLines($SealPrepared);

      $SealAppended = new Response;
      $SealAppended->Header->append('Content-Security-Policy', "default-src 'none'");
      $SealAppended->Header->append('Content-Security-Policy', "img-src 'self'", '; ');
      $SecureHeaders->seal($RealRequest, $SealAppended);
      $sealAppendedCount = $countCspLines($SealAppended);

      $SealQueued = new Response;
      $SealQueued->Header->queue('Content-Security-Policy', $altPolicy);
      $SecureHeaders->seal($RealRequest, $SealQueued);
      $sealQueuedCount = $countCspLines($SealQueued);

      yield new Assertion(
         description: 'Deferred seal() preserves handler CSP across set(), lowercase set(), __invoke(headers:), append(), and queue() while stamping all other headers',
      )
         ->expect([
            $SealSet->Header->get('Content-Security-Policy'),
            $sealSetCount,
            $SealSet->Header->get('X-Content-Type-Options'),
            $SealSet->Header->get('X-Frame-Options'),
            $SealSet->Header->get('X-XSS-Protection'),
            $SealSet->Header->get('Referrer-Policy'),
            $SealSet->Header->get('Permissions-Policy'),
            $SealSet->Header->get('Strict-Transport-Security'),
            $SealLower->Header->get('Content-Security-Policy'),
            $sealLowerCount,
            $SealPrepared->Header->get('Content-Security-Policy'),
            $sealPreparedCount,
            $SealAppended->Header->get('Content-Security-Policy'),
            $sealAppendedCount,
            $SealQueued->Header->get('Content-Security-Policy'),
            $sealQueuedCount,
         ])
         ->to->be([
            $sandboxPolicy,
            1,
            'nosniff',
            'SAMEORIGIN',
            '1; mode=block',
            'strict-origin-when-cross-origin',
            'camera=(), microphone=(), geolocation=()',
            'max-age=31536000; includeSubDomains',
            $altPolicy,
            1,
            $sandboxPolicy,
            1,
            "default-src 'none'; img-src 'self'",
            1,
            $altPolicy,
            1,
         ])
         ->assert();

      // @ 10. BC & composition: absent CSP gets fallback, repeated seal() is idempotent, stacked SecureHeaders preserves inner CSP
      $SyncDefault = new Response;
      $Configured->process($RealRequest, $SyncDefault, static fn (object $Request, object $Response): object => $Response);
      $syncDefaultCount = $countCspLines($SyncDefault);

      $SealDefault = new Response;
      $Configured->seal($RealRequest, $SealDefault);
      $Configured->seal($RealRequest, $SealDefault);
      $sealDefaultCount = $countCspLines($SealDefault);

      $SealPreserveTwice = new Response;
      $SealPreserveTwice->Header->set('Content-Security-Policy', $sandboxPolicy);
      $Configured->seal($RealRequest, $SealPreserveTwice);
      $Configured->seal($RealRequest, $SealPreserveTwice);
      $sealPreserveTwiceCount = $countCspLines($SealPreserveTwice);

      $Stacked = new Response;
      $Inner = new SecureHeaders(contentSecurityPolicy: $sandboxPolicy);
      $Outer = new SecureHeaders(contentSecurityPolicy: $defaultPolicy);
      $Outer->process($RealRequest, $Stacked, static function (object $Request, object $Response) use ($Inner): object {
         return $Inner->process($Request, $Response, static fn (object $Request, object $Response): object => $Response);
      });
      $stackedCount = $countCspLines($Stacked);

      yield new Assertion(
         description: 'Absent CSP stamps fallback, repeated seal() stays idempotent, and outer SecureHeaders preserves inner route SecureHeaders CSP',
      )
         ->expect([
            $SyncDefault->Header->get('Content-Security-Policy'),
            $syncDefaultCount,
            $SealDefault->Header->get('Content-Security-Policy'),
            $sealDefaultCount,
            $SealPreserveTwice->Header->get('Content-Security-Policy'),
            $sealPreserveTwiceCount,
            $Stacked->Header->get('Content-Security-Policy'),
            $stackedCount,
         ])
         ->to->be([
            $fallbackPolicy,
            1,
            $fallbackPolicy,
            1,
            $sandboxPolicy,
            1,
            $sandboxPolicy,
            1,
         ])
         ->assert();

      // @ 11. Real Response: empty, OWS-only, and non-ASCII CSP across set(), lowercase set(), prepare(), queue(), and preset() receive fallback
      $RealEmpty = new Response;
      $RealEmpty->Header->set('Content-Security-Policy', '');
      $Configured->seal($RealRequest, $RealEmpty);
      $realEmptyCount = $countCspLines($RealEmpty);

      $RealWsLower = new Response;
      $RealWsLower->Header->set('content-security-policy', "  \t ");
      $Configured->process($RealRequest, $RealWsLower, static fn (object $Request, object $Response): object => $Response);
      $realWsLowerCount = $countCspLines($RealWsLower);

      $RealWsPrepared = new Response;
      $RealWsPrepared(headers: ['content-security-policy' => " \t "], body: 'ws');
      $Configured->seal($RealRequest, $RealWsPrepared);
      $realWsPreparedCount = $countCspLines($RealWsPrepared);

      $RealQueuedEmpty = new Response;
      $RealQueuedEmpty->Header->queue('Content-Security-Policy', '');
      $Configured->process($RealRequest, $RealQueuedEmpty, static fn (object $Request, object $Response): object => $Response);
      $realQueuedEmptyCount = $countCspLines($RealQueuedEmpty);
      $realQueuedEmptyWire = str_contains($RealQueuedEmpty->Header->raw, "Content-Security-Policy: {$fallbackPolicy}");

      $RealQueuedWs = new Response;
      $RealQueuedWs->Header->queue('content-security-policy', "  \t ");
      $Configured->seal($RealRequest, $RealQueuedWs);
      $realQueuedWsCount = $countCspLines($RealQueuedWs);
      $realQueuedWsWire = str_contains($RealQueuedWs->Header->raw, "Content-Security-Policy: {$fallbackPolicy}");

      $RealPresetWs = new Response;
      $RealPresetWs->Header->preset('Content-Security-Policy', " \t ");
      $Configured->process($RealRequest, $RealPresetWs, static fn (object $Request, object $Response): object => $Response);
      $realPresetWsCount = $countCspLines($RealPresetWs);
      $realPresetWsValue = $RealPresetWs->Header->get('Content-Security-Policy');
      $realPresetWsWire = str_contains($RealPresetWs->Header->raw, "Content-Security-Policy: {$fallbackPolicy}");
      // @ Worker preset stays intact after clean() lifts the per-response mask
      $RealPresetWs->Header->clean();
      $realPresetWsAfterClean = $RealPresetWs->Header->get('Content-Security-Policy');

      $RealNbsp = new Response;
      $RealNbsp->Header->set('Content-Security-Policy', "\xC2\xA0");
      $Configured->process($RealRequest, $RealNbsp, static fn (object $Request, object $Response): object => $Response);
      $realNbspCount = $countCspLines($RealNbsp);

      $RealBom = new Response;
      $RealBom(headers: ['Content-Security-Policy' => "\xEF\xBB\xBF"]);
      $Configured->seal($RealRequest, $RealBom);
      $realBomCount = $countCspLines($RealBom);

      $RealMixedObs = new Response;
      $RealMixedObs->Header->set('Content-Security-Policy', "\xEF\xBB\xBFdefault-src 'none'");
      $Configured->process($RealRequest, $RealMixedObs, static fn (object $Request, object $Response): object => $Response);
      $realMixedObsCount = $countCspLines($RealMixedObs);

      $RealOwsPadded = new Response;
      $owsPadded = " \tdefault-src 'none'\t ";
      $RealOwsPadded->Header->set('Content-Security-Policy', $owsPadded);
      $Configured->process($RealRequest, $RealOwsPadded, static fn (object $Request, object $Response): object => $Response);
      $realOwsPaddedCount = $countCspLines($RealOwsPadded);

      $RealReportOnly = new Response;
      $reportOnlyPolicy = "default-src 'none'; report-uri /csp-report";
      $RealReportOnly->Header->set('Content-Security-Policy-Report-Only', $reportOnlyPolicy);
      $Configured->process($RealRequest, $RealReportOnly, static fn (object $Request, object $Response): object => $Response);
      $realReportOnlyCspCount = $countCspLines($RealReportOnly);

      yield new Assertion(
         description: 'Real Response replaces empty, OWS-only, and non-ASCII CSP across all sources, preserves OWS-padded ASCII CSP, and isolates Report-Only',
      )
         ->expect([
            $RealEmpty->Header->get('Content-Security-Policy'),
            $realEmptyCount,
            $RealWsLower->Header->get('Content-Security-Policy'),
            $realWsLowerCount,
            $RealWsPrepared->Header->get('Content-Security-Policy'),
            $realWsPreparedCount,
            $RealQueuedEmpty->Header->get('Content-Security-Policy'),
            $realQueuedEmptyCount,
            $realQueuedEmptyWire,
            $RealQueuedWs->Header->get('Content-Security-Policy'),
            $realQueuedWsCount,
            $realQueuedWsWire,
            $realPresetWsValue,
            $realPresetWsCount,
            $realPresetWsWire,
            $realPresetWsAfterClean,
            $RealNbsp->Header->get('Content-Security-Policy'),
            $realNbspCount,
            $RealBom->Header->get('Content-Security-Policy'),
            $realBomCount,
            $RealMixedObs->Header->get('Content-Security-Policy'),
            $realMixedObsCount,
            $RealOwsPadded->Header->get('Content-Security-Policy'),
            $realOwsPaddedCount,
            $RealReportOnly->Header->get('Content-Security-Policy'),
            $RealReportOnly->Header->get('Content-Security-Policy-Report-Only'),
            $realReportOnlyCspCount,
         ])
         ->to->be([
            $fallbackPolicy,
            1,
            $fallbackPolicy,
            1,
            $fallbackPolicy,
            1,
            $fallbackPolicy,
            1,
            true,
            $fallbackPolicy,
            1,
            true,
            $fallbackPolicy,
            1,
            true,
            " \t ",
            $fallbackPolicy,
            1,
            $fallbackPolicy,
            1,
            $fallbackPolicy,
            1,
            $owsPadded,
            1,
            $fallbackPolicy,
            $reportOnlyPolicy,
            1,
         ])
         ->assert();

      // @ 12. Preset CSP preserved when active, replaced with fallback after Header->remove('Content-Security-Policy')
      $PresetKept = new Response;
      $PresetKept->Header->preset('Content-Security-Policy', $presetPolicy);
      $Configured->process($RealRequest, $PresetKept, static fn (object $Request, object $Response): object => $Response);
      $presetKeptCount = $countCspLines($PresetKept);

      $PresetRemoved = new Response;
      $PresetRemoved->Header->preset('Content-Security-Policy', $presetPolicy);
      $PresetRemoved->Header->remove('Content-Security-Policy');
      $removedBeforeStamp = $PresetRemoved->Header->get('Content-Security-Policy');
      $Configured->process($RealRequest, $PresetRemoved, static fn (object $Request, object $Response): object => $Response);
      $presetRemovedCount = $countCspLines($PresetRemoved);
      $presetRemovedValue = $PresetRemoved->Header->get('Content-Security-Policy');
      $presetRemovedWireOk = str_contains($PresetRemoved->Header->raw, "Content-Security-Policy: {$fallbackPolicy}");
      // @ Worker preset stays intact after clean() lifts the per-response mask
      $PresetRemoved->Header->clean();
      $presetAfterClean = $PresetRemoved->Header->get('Content-Security-Policy');

      yield new Assertion(
         description: 'Preset CSP is preserved when active and falls back to SecureHeaders after remove() without mutating worker preset',
      )
         ->expect([
            $PresetKept->Header->get('Content-Security-Policy'),
            $presetKeptCount,
            $removedBeforeStamp,
            $presetRemovedValue,
            $presetRemovedCount,
            $presetRemovedWireOk,
            $presetAfterClean,
         ])
         ->to->be([
            $presetPolicy,
            1,
            '',
            $fallbackPolicy,
            1,
            true,
            $presetPolicy,
         ])
         ->assert();

      // @ 13. Worker reuse: custom CSP from both set() and prepare() never leaks into subsequent requests after Header::clean()
      $Reusable = new Response;
      $SecureHeaders->process($RealRequest, $Reusable, static function (object $Request, object $Response) use ($sandboxPolicy): object {
         /** @var Response $Response */
         $Response->Header->set('Content-Security-Policy', $sandboxPolicy);

         return $Response;
      });
      $req1Count = $countCspLines($Reusable);
      $req1Csp = $Reusable->Header->get('Content-Security-Policy');

      $Reusable->Header->clean();
      $SecureHeaders->process($RealRequest, $Reusable, static fn (object $Request, object $Response): object => $Response);
      $req2Count = $countCspLines($Reusable);
      $req2Csp = $Reusable->Header->get('Content-Security-Policy');
      $req2WireOk = str_contains($Reusable->Header->raw, "Content-Security-Policy: {$defaultPolicy}");

      $Reusable->Header->clean();
      $SecureHeaders->process($RealRequest, $Reusable, static function (object $Request, object $Response) use ($altPolicy): object {
         /** @var Response $Response */
         return $Response(headers: ['Content-Security-Policy' => $altPolicy]);
      });
      $req3Count = $countCspLines($Reusable);
      $req3Csp = $Reusable->Header->get('Content-Security-Policy');

      $Reusable->Header->clean();
      $SecureHeaders->process($RealRequest, $Reusable, static fn (object $Request, object $Response): object => $Response);
      $req4Count = $countCspLines($Reusable);
      $req4Csp = $Reusable->Header->get('Content-Security-Policy');
      $req4WireOk = str_contains($Reusable->Header->raw, "Content-Security-Policy: {$defaultPolicy}");

      yield new Assertion(
         description: 'Reused worker Response does not leak custom CSP from set() or prepare() across requests after Header::clean()',
      )
         ->expect([
            $req1Csp,
            $req1Count,
            $req2Csp,
            $req2Count,
            $req2WireOk,
            $req3Csp,
            $req3Count,
            $req4Csp,
            $req4Count,
            $req4WireOk,
         ])
         ->to->be([
            $sandboxPolicy,
            1,
            $defaultPolicy,
            1,
            true,
            $altPolicy,
            1,
            $defaultPolicy,
            1,
            true,
         ])
         ->assert();

      // @ 14. Deferred seal() with hsts: false on real Response preserves CSP and omits HSTS
      $RealNoHsts = new Response;
      $RealNoHsts->Header->set('Content-Security-Policy', $sandboxPolicy);
      $NoHsts->seal($RealRequest, $RealNoHsts);
      yield new Assertion(
         description: 'Deferred seal() with hsts: false preserves CSP and leaves HSTS empty on real Response',
      )
         ->expect([
            $RealNoHsts->Header->get('Content-Security-Policy'),
            $RealNoHsts->Header->get('Strict-Transport-Security'),
            $countCspLines($RealNoHsts),
         ])
         ->to->be([
            $sandboxPolicy,
            '',
            1,
         ])
         ->assert();
   })
);
