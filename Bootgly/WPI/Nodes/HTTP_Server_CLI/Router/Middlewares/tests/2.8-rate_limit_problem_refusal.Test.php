<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ABI\Resources\Cache;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middleware\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit\Algorithms;


return new Test(
   description: 'RateLimit should answer problem+json refusals on per-key and global limits, honor Fallback, and negotiate Accept per RFC 9110',
   test: new Assertions(Case: function (): Generator {
      // !
      $createMocks = require __DIR__ . '/0.mock.php';
      $passthrough = static function (object $Request, object $Response): object {
         $Response->Body->raw = 'ok';

         return $Response;
      };
      $makeCache = static function (Clock $Clock): Cache {
         return new Cache([
            'driver' => 'memory',
            'prefix' => 'ratelimit:',
            'clock' => $Clock,
         ]);
      };
      $expectedProblem = '{"type":"about:blank","title":"Too Many Requests","status":429}';

      // # 1: Accept header negotiation & RFC 9110 §12.5.1 edge-case matrix
      $preferTrue = [
         'exact application/json' => 'application/json',
         'exact application/problem+json' => 'application/problem+json',
         'structured +json suffix' => 'application/vnd.api+json',
         'application/*+json' => 'application/*+json',
         'custom type/subtype+json' => 'text/custom+json',
         'axios default' => 'application/json, text/plain, */*',
         'json higher q than html' => 'text/html;q=0.5, application/json;q=0.9',
         'json earlier on tie' => 'application/json, text/html',
         'specific json beats */* tie' => '*/*, application/json',
         'specific json beats text/* tie' => 'text/*, application/json',
         'case-insensitive and params before/after q' => 'APPLICATION/JSON; CHARSET=UTF-8; Q=0.8; ext=1; flag',
         'quoted param with comma and semicolon' => 'application/ld+json; profile="http://example.com/a,b;c"; q=0.9, text/html; q=0.5',
         'problem+json preferred despite json q=0' => 'application/json;q=0, application/problem+json;q=0.8',
         'vnd+json preferred despite json q=0' => 'application/json;q=0, application/vnd.api+json;q=0.8',
         'malformed sibling ignored before valid json' => 'not-a-type, application/json;q=0.7',
         'small positive q' => 'application/json;q=0.001',
         'json with trailing empty semicolon' => 'application/json;',
         'application/* skipped alongside json' => 'application/*, application/json',
         'two positive-q json ranges pick highest q' => 'application/json;q=0.5, text/html;q=0.7, application/vnd.api+json;q=0.9',
         'higher-q json beats lower-q problem+json only when problem+json is parameterized' => 'application/problem+json;charset=latin1;q=0, application/json',
         'bare problem+json not clobbered by parameterized variant q=0' => 'application/problem+json;q=1.0, application/problem+json;charset=iso-8859-1;q=0',
         'bare json not clobbered by parameterized lower-q variant' => 'application/json;q=0.9, application/json;profile="legacy";q=0.1, text/html;q=0.5',
         'duplicate json preserves earliest order on equal q' => 'application/json;q=0.9, text/html;q=0.9, application/json;q=0.9',
         'explicit text/html q=0 overrides */* wildcard' => 'text/html;q=0, */*;q=0.9, application/json;q=0.8',
         'explicit text/html q=0 overrides text/* wildcard' => 'text/html;q=0, text/*;q=0.9, application/json;q=0.8',
         'explicit lower text/html overrides higher text/* wildcard' => 'text/html;q=0.5, text/*;q=0.9, application/json;q=0.8',
         'escaped quote inside quoted param' => 'application/json; p="a\"b"; q=0.9',
         'invalid */html ignored beside valid json' => '*/html, application/json;q=0.5',
         'exact 8192 bytes cap admitted' => 'application/json' . str_repeat(' ', 8192 - 16),
         'exact 64 ranges cap admitted' => str_repeat('a/b;q=0.1,', 63) . 'application/json',
         'exact 16 params cap admitted' => 'application/json' . str_repeat(';p=1', 16),
      ];
      foreach ($preferTrue as $label => $accept) {
         yield new Assertion(description: "Refusal::prefer() returns true for {$label}")
            ->expect(Refusal::prefer($accept))
            ->to->be(true)
            ->assert();
      }

      $preferFalse = [
         'null Accept' => null,
         'empty Accept' => '',
         'whitespace Accept' => " \t ",
         'curl wildcard' => '*/*',
         'application wildcard' => 'application/*',
         'browser default' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
         'html higher q than json' => 'text/html;q=0.9, application/json;q=0.5',
         'json first but lower q' => 'application/json;q=0.5, text/html;q=0.9',
         'html earlier on tie' => 'text/html, application/json',
         'duplicate html preserves earliest order on equal q' => 'text/html;q=0.9, application/json;q=0.9, text/html;q=0.9',
         'RFC 9110 parameterized html not clobbered by lower-q sibling' => 'text/html;q=0.7, text/html;level=1, text/html;level=2;q=0.4, application/json;q=0.5',
         'wildcard higher q than json' => 'application/json;q=0.5, */*;q=0.8',
         'text wildcard higher q than json' => 'application/json;q=0.5, text/*;q=0.8',
         'json q=0' => 'application/json;q=0',
         'json q=0.0' => 'application/json;q=0.0',
         'json q=0.000' => 'application/json;q=0.000',
         'json q=0 with wildcard' => 'application/json;q=0, */*;q=0.8',
         'problem+json explicitly refused with q=0' => 'application/problem+json;q=0, application/json;q=1',
         'problem+json weighted below html' => 'application/problem+json;q=0.5, text/html;q=0.8, application/json;q=0.9',
         'duplicate json last q=0 wins' => 'application/json;q=0.9, application/json;q=0',
         'malformed q alpha' => 'application/json;q=abc',
         'malformed q > 1' => 'application/json;q=1.5',
         'malformed q negative' => 'application/json;q=-0.5',
         'malformed q 4 decimals' => 'application/json;q=0.1234',
         'malformed q trailing LF' => "application/json;q=0.9\n",
         'malformed q empty' => 'application/json;q=',
         'malformed q quoted' => 'application/json;q="0.9"',
         'malformed bare q' => 'application/json;q',
         'malformed bare q after weight' => 'application/json;q=0.9;q',
         'malformed duplicate q' => 'application/json;q=0.9;q=0.8',
         'malformed bare param before q' => 'application/json;bogus;q=0.9',
         'malformed empty param value' => 'application/json;p=',
         'malformed unquoted space in param value' => 'application/json;p=a b',
         'malformed wildcard type' => '*/json',
         'malformed wildcard +json' => '*/problem+json',
         'malformed bare +json' => 'application/+json',
         'malformed spaces around slash' => 'application / json',
         'quoted comma smuggling' => 'text/html; p="foo\", application/json, \"bar", text/plain',
         'unterminated quote before json' => 'text/html; p="unterminated, application/json',
         'unterminated quote after json fails closed' => 'application/json, a/b; p="unterminated, application/problem+json;q=0',
         'trailing junk after quoted param' => 'application/json; p="abc"junk; q=0.9',
         'double quoted segments inside one param' => 'application/json; p="a" "b"; q=0.9',
         'C0 control byte in quoted param' => "application/json; p=\"a\x00b\r\nc\"; q=0.9",
         'oversized 8193 bytes fails closed' => 'application/json' . str_repeat(' ', 8193 - 16),
         'over 64 ranges cap fails closed' => str_repeat('a/b;q=0.1,', 64) . 'application/json',
         'over 64 ranges hiding trailing problem+json q=0 fails closed' => 'application/json, ' . str_repeat('a/b, ', 63) . 'application/problem+json;q=0',
         'over 16 params cap without q=0 fails closed' => 'application/json' . str_repeat(';p=1', 17),
         'over 16 params cap hiding q=0 fails closed' => 'application/json' . str_repeat(';p=1', 17) . ';q=0',
      ];
      foreach ($preferFalse as $label => $accept) {
         yield new Assertion(description: "Refusal::prefer() returns false for {$label}")
            ->expect(Refusal::prefer($accept))
            ->to->be(false)
            ->assert();
      }

      // # 2: Refusal::encode() & direct Refusal::respond() unit coverage
      yield new Assertion(description: 'Refusal::encode() formats 429 without detail')
         ->expect(Refusal::encode(429))
         ->to->be($expectedProblem)
         ->assert();

      yield new Assertion(description: 'Refusal::encode() honors custom title and empty-string default')
         ->expect(
            Refusal::encode(429, title: 'Quota Exceeded') === '{"type":"about:blank","title":"Quota Exceeded","status":429}'
            && Refusal::encode(429, title: '') === $expectedProblem
         )
         ->to->be(true)
         ->assert();

      yield new Assertion(description: 'Refusal::encode() preserves slashes and unicode unescaped')
         ->expect(Refusal::encode(403, detail: 'Ação /api não permitida'))
         ->to->be('{"type":"about:blank","title":"Forbidden","status":403,"detail":"Ação /api não permitida"}')
         ->assert();

      yield new Assertion(description: 'Refusal::encode() falls back cleanly for unknown status codes and invalid UTF-8')
         ->expect(
            Refusal::encode(599) === '{"type":"about:blank","title":"Error","status":599}'
            && Refusal::encode(429, detail: "\xB1\x31") === '{"type":"about:blank","title":"Error","status":429}'
         )
         ->to->be(true)
         ->assert();

      // @ Direct Refusal::respond() with custom title, preset/outer Content-Type clearing, non-callable Response, and non-object __invoke return
      [$ReqJson] = $createMocks(requestHeaders: ['Accept' => 'application/json']);
      $RealPreset = new Response;
      $RealPreset->Header->preset('Content-Type', 'text/plain');
      $DirectJson = Refusal::respond($ReqJson, $RealPreset, code: 429, body: 'Too Many Requests', title: 'Custom Limit');
      $DirectJson->Header->build();

      [$ReqText] = $createMocks(requestHeaders: ['Accept' => 'text/html']);
      $RealOuterCT = new Response;
      $RealOuterCT->Header->set('Content-Type', 'application/json');
      $DirectText = Refusal::respond($ReqText, $RealOuterCT, code: 429, body: 'Too Many Requests');
      $DirectText->Header->build();

      $NonCallable = new class {
         public int $code = 200;
      };
      $MarkedNonCallable = Refusal::respond(new stdClass, $NonCallable, code: 429, body: 'Too Many Requests');

      $VoidCallable = new class {
         public int $code = 200;
         public string $body = '';
         /** @param array<string,string> $headers */
         public function __invoke (int $code = 200, array $headers = [], string $body = ''): void
         {
            $this->code = $code;
            $this->body = $body;
         }
      };
      $MarkedVoidCallable = Refusal::respond(new stdClass, $VoidCallable, code: 429, body: 'Plain');

      yield new Assertion(description: 'Refusal::respond() overrides preset/stale Content-Type, forwards custom title, and handles minimal Response doubles')
         ->expect(
            $DirectJson->code === 429
            && str_contains($DirectJson->Header->raw, 'Content-Type: application/problem+json')
            && $DirectJson->Body->raw === '{"type":"about:blank","title":"Custom Limit","status":429}'
            && $DirectText->code === 429
            && str_contains($DirectText->Header->raw, 'Content-Type: text/html; charset=UTF-8')
            && $DirectText->Body->raw === 'Too Many Requests'
            && $MarkedNonCallable === $NonCallable
            && $NonCallable->code === 429
            && $MarkedVoidCallable === $VoidCallable
            && $VoidCallable->code === 429
            && $VoidCallable->body === 'Plain'
         )
         ->to->be(true)
         ->assert();

      // # 3: Per-key 429 — JSON preferred vs non-JSON text fallback
      $Clock = new Clock(100);
      $RateLimit = new RateLimit(
         limit: 1,
         window: 60,
         algorithm: Algorithms::Fixed,
         clock: $Clock,
         Cache: $makeCache($Clock),
         scope: 'mw7-per-key'
      );

      // Consume the single allowed request
      [$Request, $Response] = $createMocks(requestProps: ['peer' => '203.0.113.10']);
      $RateLimit->process($Request, $Response, $passthrough);

      // Over-limit with Accept: application/json
      [$Request, $Response] = $createMocks(
         requestHeaders: ['Accept' => 'application/json'],
         requestProps: ['peer' => '203.0.113.10']
      );
      $Result = $RateLimit->process($Request, $Response, $passthrough);

      yield new Assertion(description: 'Per-key 429 with JSON Accept returns problem+json and preserves all rate-limit headers')
         ->expect(
            $Result->code === 429
            && $Result->Header->get('Content-Type') === Refusal::CONTENT_TYPE
            && $Result->Body->raw === $expectedProblem
            && $Result->Header->get('X-RateLimit-Limit') === '1'
            && $Result->Header->get('X-RateLimit-Remaining') === '0'
            && $Result->Header->get('X-RateLimit-Reset') === '160'
            && $Result->Header->get('Retry-After') === '60'
            && $Result->Header->get('Vary') === 'Accept'
         )
         ->to->be(true)
         ->assert();

      // Over-limit with browser Accept (keeps text body)
      [$Request, $Response] = $createMocks(
         requestHeaders: ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'],
         requestProps: ['peer' => '203.0.113.10']
      );
      $Result = $RateLimit->process($Request, $Response, $passthrough);

      yield new Assertion(description: 'Per-key 429 with browser Accept keeps text body and rate-limit headers')
         ->expect(
            $Result->code === 429
            && $Result->Header->get('Content-Type') === null
            && $Result->Body->raw === 'Too Many Requests'
            && $Result->Header->get('X-RateLimit-Limit') === '1'
            && $Result->Header->get('X-RateLimit-Remaining') === '0'
            && $Result->Header->get('X-RateLimit-Reset') === '160'
            && $Result->Header->get('Retry-After') === '60'
            && $Result->Header->get('Vary') === 'Accept'
         )
         ->to->be(true)
         ->assert();

      // # 4: Global-limit 429 — JSON preferred vs absent Accept
      $Clock = new Clock(200);
      $RateLimit = new RateLimit(
         limit: 10,
         window: 60,
         globalLimit: 1,
         algorithm: Algorithms::Fixed,
         clock: $Clock,
         Cache: $makeCache($Clock),
         scope: 'mw7-global'
      );

      // Consume the global limit from peer 1
      [$Request, $Response] = $createMocks(requestProps: ['peer' => '198.51.100.1']);
      $RateLimit->process($Request, $Response, $passthrough);

      // Peer 2 hits global ceiling with JSON Accept
      [$Request, $Response] = $createMocks(
         requestHeaders: ['Accept' => 'application/problem+json'],
         requestProps: ['peer' => '198.51.100.2']
      );
      $Result = $RateLimit->process($Request, $Response, $passthrough);

      yield new Assertion(description: 'Global-limit 429 with JSON Accept returns problem+json and preserves rate-limit headers')
         ->expect(
            $Result->code === 429
            && $Result->Header->get('Content-Type') === Refusal::CONTENT_TYPE
            && $Result->Body->raw === $expectedProblem
            && $Result->Header->get('X-RateLimit-Limit') === '10'
            && $Result->Header->get('X-RateLimit-Remaining') === '9'
            && $Result->Header->get('X-RateLimit-Reset') === '260'
            && $Result->Header->get('Retry-After') === '60'
            && $Result->Header->get('Vary') === 'Accept'
         )
         ->to->be(true)
         ->assert();

      // Peer 3 hits global ceiling without Accept
      $called = false;
      [$Request, $Response] = $createMocks(requestProps: ['peer' => '198.51.100.3']);
      $Result = $RateLimit->process($Request, $Response, static function (object $Request, object $Response) use (&$called): object {
         $called = true;

         return $Response;
      });

      yield new Assertion(description: 'Global-limit 429 without Accept keeps Too Many Requests text body and rate-limit headers without invoking next')
         ->expect(
            $called === false
            && $Result->code === 429
            && $Result->Header->get('Content-Type') === null
            && $Result->Body->raw === 'Too Many Requests'
            && $Result->Header->get('X-RateLimit-Limit') === '10'
            && $Result->Header->get('X-RateLimit-Remaining') === '9'
            && $Result->Header->get('X-RateLimit-Reset') === '260'
            && $Result->Header->get('Retry-After') === '60'
            && $Result->Header->get('Vary') === 'Accept'
         )
         ->to->be(true)
         ->assert();

      // # 4b: Default Sliding algorithm refusal returns problem+json and skips next
      $SlidingClock = new Clock(250);
      $SlidingLimit = new RateLimit(
         limit: 1,
         window: 60,
         clock: $SlidingClock,
         Cache: $makeCache($SlidingClock),
         scope: 'mw7-sliding'
      );
      [$Request, $Response] = $createMocks(requestProps: ['peer' => '198.51.100.40']);
      $SlidingLimit->process($Request, $Response, $passthrough);

      $slidingCalled = false;
      [$Request, $Response] = $createMocks(
         requestHeaders: ['Accept' => 'application/json'],
         requestProps: ['peer' => '198.51.100.40']
      );
      $SlidingResult = $SlidingLimit->process($Request, $Response, static function (object $Request, object $Response) use (&$slidingCalled): object {
         $slidingCalled = true;

         return $Response;
      });

      yield new Assertion(description: 'Default Algorithms::Sliding 429 with JSON Accept returns problem+json and skips next')
         ->expect(
            $slidingCalled === false
            && $SlidingResult->code === 429
            && $SlidingResult->Header->get('Content-Type') === Refusal::CONTENT_TYPE
            && $SlidingResult->Body->raw === $expectedProblem
            && $SlidingResult->Header->get('Retry-After') !== null
            && $SlidingResult->Header->get('Vary') === 'Accept'
         )
         ->to->be(true)
         ->assert();

      // # 5: Custom Fallback on BOTH per-key and global-limit 429 (takes precedence over Accept: application/json)
      $Clock = new Clock(300);
      $seen = [];
      $Fallback = static function (object $Request, object $Response) use (&$seen): object {
         $seen = [
            'code' => $Response->code,
            'limit' => $Response->Header->get('X-RateLimit-Limit'),
            'remaining' => $Response->Header->get('X-RateLimit-Remaining'),
            'reset' => $Response->Header->get('X-RateLimit-Reset'),
            'retry' => $Response->Header->get('Retry-After'),
            'vary' => $Response->Header->get('Vary'),
         ];
         $Response->Header->set('Content-Type', 'application/json');

         return $Response(code: 200, body: '{"error":"slow_down"}');
      };
      $RateLimit = new RateLimit(
         limit: 1,
         window: 60,
         globalLimit: 1,
         algorithm: Algorithms::Fixed,
         clock: $Clock,
         Cache: $makeCache($Clock),
         scope: 'mw7-fallback-return',
         Fallback: $Fallback
      );

      [$Request, $Response] = $createMocks(requestProps: ['peer' => '203.0.113.20']);
      $RateLimit->process($Request, $Response, $passthrough);

      [$Request, $Response] = $createMocks(
         requestHeaders: ['Accept' => 'application/json'],
         requestProps: ['peer' => '203.0.113.20']
      );
      $Result = $RateLimit->process($Request, $Response, $passthrough);

      yield new Assertion(description: 'RateLimit exposes configured Fallback property')
         ->expect($RateLimit->Fallback)
         ->to->be($Fallback)
         ->assert();

      yield new Assertion(description: 'RateLimit Fallback sees primed 429 and stamped rate-limit headers (no forced Vary: Accept)')
         ->expect($seen)
         ->to->be([
            'code' => 429,
            'limit' => '1',
            'remaining' => '0',
            'reset' => '360',
            'retry' => '60',
            'vary' => null,
         ])
         ->assert();

      yield new Assertion(description: 'RateLimit Fallback overrides Accept: application/json, keeps 429, and omits Vary: Accept')
         ->expect(
            $Result->code === 429
            && $Result->Header->get('Content-Type') === 'application/json'
            && $Result->Body->raw === '{"error":"slow_down"}'
            && $Result->Header->get('Retry-After') === '60'
            && $Result->Header->get('Vary') === null
         )
         ->to->be(true)
         ->assert();

      // @ Global-limit returning Fallback (peer 2 hits globalLimit: 1 with Accept: application/json)
      $seen = [];
      [$Request, $Response] = $createMocks(
         requestHeaders: ['Accept' => 'application/json'],
         requestProps: ['peer' => '203.0.113.21']
      );
      $GlobalFallbackResult = $RateLimit->process($Request, $Response, $passthrough);

      yield new Assertion(description: 'Global-limit returning Fallback keeps 429, preserves rate-limit headers, and omits Vary: Accept')
         ->expect(
            $seen['code'] === 429
            && $seen['retry'] === '60'
            && $seen['vary'] === null
            && $GlobalFallbackResult->code === 429
            && $GlobalFallbackResult->Body->raw === '{"error":"slow_down"}'
            && $GlobalFallbackResult->Header->get('Retry-After') === '60'
            && $GlobalFallbackResult->Header->get('Vary') === null
         )
         ->to->be(true)
         ->assert();

      // @ Fresh Response returned by RateLimit Fallback preserves X-RateLimit-* and Retry-After
      $FreshClock = new Clock(350);
      $FreshResponse = new Response(code: 200, headers: ['Content-Type' => 'application/json'], body: '{"fresh":429}');
      $FreshLimit = new RateLimit(
         limit: 1,
         window: 60,
         algorithm: Algorithms::Fixed,
         clock: $FreshClock,
         Cache: $makeCache($FreshClock),
         scope: 'mw7-fallback-fresh',
         Fallback: static fn (): Response => $FreshResponse
      );
      [$Request, $Response] = $createMocks(requestProps: ['peer' => '203.0.113.25']);
      $FreshLimit->process($Request, $Response, $passthrough);
      [$Request, $Response] = $createMocks(
         requestHeaders: ['Accept' => 'application/json'],
         requestProps: ['peer' => '203.0.113.25']
      );
      $FreshResult = $FreshLimit->process($Request, $Response, $passthrough);

      yield new Assertion(description: 'RateLimit Fallback returning a fresh Response normalizes 429 and preserves X-RateLimit-* and Retry-After')
         ->expect(
            $FreshResult === $FreshResponse
            && $FreshResult->code === 429
            && $FreshResult->Header->get('X-RateLimit-Limit') === '1'
            && $FreshResult->Header->get('X-RateLimit-Remaining') === '0'
            && $FreshResult->Header->get('X-RateLimit-Reset') === '410'
            && $FreshResult->Header->get('Retry-After') === '60'
            && $FreshResult->Header->get('Vary') === ''
         )
         ->to->be(true)
         ->assert();

      // # 6: Custom Fallback throwing on BOTH per-key and global-limit 429 preserves headers and omits Vary: Accept
      $Clock = new Clock(400);
      $RateLimit = new RateLimit(
         limit: 1,
         window: 60,
         globalLimit: 1,
         algorithm: Algorithms::Fixed,
         clock: $Clock,
         Cache: $makeCache($Clock),
         scope: 'mw7-fallback-throw',
         Fallback: static function (object $Request, object $Response): never {
            throw new RuntimeException('rate limited');
         }
      );

      // Consume limit from peer 1
      [$Request, $Response] = $createMocks(requestProps: ['peer' => '203.0.113.30']);
      $RateLimit->process($Request, $Response, $passthrough);

      // Per-key throw (peer 1)
      $perKeyThrown = false;
      [$Request, $Response] = $createMocks(
         requestHeaders: ['Accept' => 'application/json'],
         requestProps: ['peer' => '203.0.113.30']
      );
      try {
         $RateLimit->process($Request, $Response, $passthrough);
      }
      catch (RuntimeException $Exception) {
         $perKeyThrown = ($Exception->getMessage() === 'rate limited');
      }

      yield new Assertion(description: 'Per-key Fallback throw propagates cleanly with rate-limit headers intact and no Vary')
         ->expect(
            $perKeyThrown === true
            && $Response->code === 429
            && $Response->Header->get('X-RateLimit-Limit') === '1'
            && $Response->Header->get('X-RateLimit-Remaining') === '0'
            && $Response->Header->get('X-RateLimit-Reset') === '460'
            && $Response->Header->get('Retry-After') === '60'
            && $Response->Header->get('Vary') === null
         )
         ->to->be(true)
         ->assert();

      // Global-limit throw (peer 2)
      $globalThrown = false;
      [$Request, $Response] = $createMocks(
         requestHeaders: ['Accept' => 'application/json'],
         requestProps: ['peer' => '203.0.113.31']
      );
      try {
         $RateLimit->process($Request, $Response, $passthrough);
      }
      catch (RuntimeException $Exception) {
         $globalThrown = ($Exception->getMessage() === 'rate limited');
      }

      yield new Assertion(description: 'Global-limit Fallback throw propagates cleanly with rate-limit headers intact and no Vary')
         ->expect(
            $globalThrown === true
            && $Response->code === 429
            && $Response->Header->get('X-RateLimit-Limit') === '1'
            && $Response->Header->get('X-RateLimit-Remaining') === '0'
            && $Response->Header->get('X-RateLimit-Reset') === '460'
            && $Response->Header->get('Retry-After') === '60'
            && $Response->Header->get('Vary') === null
         )
         ->to->be(true)
         ->assert();
   })
);
