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
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Validation\Schema;
use Bootgly\ADI\Validation\Schema\Formats;


return new Test(
   description: 'It should handle P27 delimiter-safe patterns, fail-closed PCRE/UTF-8 aborts and strict format validation',
   test: new Assertions(Case: function (): Generator {
      // @ P27: patterns with unescaped `/`, escaped `\/`, `~`, `\~`, `\\~`, `\\\~`, `#`, `[~]`, trailing even `\\`, long >1024B and Unicode
      $longPattern = '^' . str_repeat('a', 1100) . '$';

      yield new Assertion(description: 'Patterns with slashes, tildes, escaped tildes, hashes, even backslashes, >1KiB length and Unicode match without warnings')
         ->expect([
            Schema::check(['type' => 'string', 'pattern' => '^https?://example\.com/path$'], 'https://example.com/path'),
            Schema::check(['type' => 'string', 'pattern' => '^https?:\/\/'], 'https://bootgly.com'),
            Schema::check(['type' => 'string', 'pattern' => '^~foo~$'], '~foo~'),
            Schema::check(['type' => 'string', 'pattern' => '^\~foo$'], '~foo'),
            Schema::check(['type' => 'string', 'pattern' => '^\\\\~foo$'], '\\~foo'),
            Schema::check(['type' => 'string', 'pattern' => '^\\\\\~foo$'], '\\~foo'),
            Schema::check(['type' => 'string', 'pattern' => '^foo\\\\$'], 'foo\\'),
            Schema::check(['type' => 'string', 'pattern' => '^#bar#$'], '#bar#'),
            Schema::check(['type' => 'string', 'pattern' => '^[~]+$'], '~~~'),
            Schema::check(['type' => 'string', 'pattern' => '^\p{L}+$'], 'Olá'),
            Schema::check(['type' => 'string', 'pattern' => $longPattern], str_repeat('a', 1100)),
         ])
         ->to->be(array_fill(0, 11, []))
         ->assert();

      yield new Assertion(description: 'Pattern rejects non-matches, trailing newlines ($ with /D) and invalid UTF-8 strings')
         ->expect([
            Schema::check(['type' => 'string', 'pattern' => '^[a-z]+$'], "abc\n"),
            Schema::check(['type' => 'string', 'pattern' => '^https?://'], 'ftp://example.com'),
            Schema::check(['type' => 'string', 'pattern' => '^~foo~$'], 'foo'),
            Schema::check(['type' => 'string', 'pattern' => '^.+$'], "\xFF\xFE"),
            Schema::check(['not' => ['type' => 'string', 'pattern' => '^.+$']], "\xFF\xFE"),
            Schema::check(['not' => ['type' => 'string', 'minLength' => 1]], "\xFF\xFE"),
         ])
         ->to->be([
            ['$: does not match ^[a-z]+$'],
            ['$: does not match ^https?://'],
            ['$: does not match ^~foo~$'],
            ['$: pattern evaluation failed'],
            ['$: pattern evaluation failed'],
            ['$: invalid UTF-8 string'],
         ])
         ->assert();

      // @ P27: invalid pattern syntax fails upfront with InvalidArgumentException
      $syntaxErrors = [];
      foreach (['[unterminated', '(unclosed', 'trailing\\', "has\0nul", "\xFF\xFE"] as $badPattern) {
         try {
            Schema::check(['type' => 'string', 'pattern' => $badPattern], 'abc');
            $syntaxErrors[] = 'none';
         }
         catch (InvalidArgumentException) {
            $syntaxErrors[] = 'rejected';
         }
      }

      yield new Assertion(description: 'Invalid regex patterns throw InvalidArgumentException upfront')
         ->expect($syntaxErrors)
         ->to->be(['rejected', 'rejected', 'rejected', 'rejected', 'rejected'])
         ->assert();

      // @ R1-01 / P27: PCRE backtrack limit aborts fail-closed without inverting inside not/if/anyOf/oneOf/contains/extract or amplifying arrays
      $previousLimit = ini_get('pcre.backtrack_limit');
      ini_set('pcre.backtrack_limit', '10');
      $redosInput = str_repeat('a', 30) . 'b';
      $redosPattern = ['type' => 'string', 'pattern' => '^(a+)+$'];
      try {
         $directResult = Schema::check($redosPattern, $redosInput);
         $notResult = Schema::check(['not' => $redosPattern], $redosInput);
         $ifResult = Schema::check(['if' => $redosPattern, 'then' => false, 'else' => true], $redosInput);
         $anyOfResult = Schema::check(['anyOf' => [$redosPattern, ['type' => 'string']]], $redosInput);
         $oneOfResult = Schema::check(['oneOf' => [$redosPattern, ['type' => 'string']]], $redosInput);
         $containsResult = Schema::check(['type' => 'array', 'contains' => $redosPattern, 'minContains' => 0], [$redosInput]);
         $arrayStopResult = Schema::check(['type' => 'array', 'items' => $redosPattern], array_fill(0, 50, $redosInput));

         $extractAborted = false;
         try {
            Schema::extract(['if' => $redosPattern, 'then' => ['x-ref' => 'a'], 'else' => ['x-ref' => 'b']], $redosInput, 'x-ref');
         }
         catch (InvalidArgumentException) {
            $extractAborted = true;
         }
      }
      finally {
         if ($previousLimit !== false) {
            ini_set('pcre.backtrack_limit', $previousLimit);
         }
      }

      yield new Assertion(description: 'PCRE backtrack limit error aborts immediately and never inverts inside combinators, arrays or extract()')
         ->expect([
            $directResult,
            $notResult,
            $ifResult,
            $anyOfResult,
            $oneOfResult,
            $containsResult,
            $arrayStopResult,
            $extractAborted,
         ])
         ->to->be([
            ['$: pattern evaluation failed'],
            ['$: pattern evaluation failed'],
            ['$: pattern evaluation failed'],
            ['$: pattern evaluation failed'],
            ['$: pattern evaluation failed'],
            ['$[0]: pattern evaluation failed'],
            ['$[0]: pattern evaluation failed'],
            true,
         ])
         ->assert();

      // @ Format: non-strings ignore `format` (Draft 2020-12), direct unknown format throws
      $unknownFormatThrew = false;
      try {
         Formats::check('unknown', 'x');
      }
      catch (InvalidArgumentException) {
         $unknownFormatThrew = true;
      }

      yield new Assertion(description: 'Non-string values ignore format when type is omitted and unknown direct format throws')
         ->expect([Schema::check(['format' => 'uuid'], 12345), $unknownFormatThrew])
         ->to->be([[], true])
         ->assert();

      // @ Format: uuid
      yield new Assertion(description: 'format: uuid validates canonical 8-4-4-4-12 UUIDs and rejects malformed or NUL/newline inputs')
         ->expect([
            Schema::check(['format' => 'uuid'], '550e8400-e29b-41d4-a716-446655440000'),
            Schema::check(['format' => 'uuid'], '00000000-0000-0000-0000-000000000000'),
            Schema::check(['format' => 'uuid'], 'FFFFFFFF-FFFF-FFFF-FFFF-FFFFFFFFFFFF'),
            Schema::check(['format' => 'uuid'], '{550e8400-e29b-41d4-a716-446655440000}'),
            Schema::check(['format' => 'uuid'], "550e8400-e29b-41d4-a716-446655440000\n"),
            Schema::check(['format' => 'uuid'], "550e8400-e29b-41d4-a716-446655440000\0"),
         ])
         ->to->be([
            [],
            [],
            [],
            ['$: expected format uuid'],
            ['$: expected format uuid'],
            ['$: expected format uuid'],
         ])
         ->assert();

      // @ Format: date (calendar checkdate + NUL/newline rejection)
      yield new Assertion(description: 'format: date validates real calendar dates (leap years included) and rejects overflows and NUL bytes')
         ->expect([
            Schema::check(['format' => 'date'], '2024-02-29'),
            Schema::check(['format' => 'date'], '2000-02-29'),
            Schema::check(['format' => 'date'], '0000-02-29'),
            Schema::check(['format' => 'date'], '2023-02-29'),
            Schema::check(['format' => 'date'], '1900-02-29'),
            Schema::check(['format' => 'date'], '2024-04-31'),
            Schema::check(['format' => 'date'], "2024-02-29\n"),
            Schema::check(['format' => 'date'], "2024-02-29\0"),
         ])
         ->to->be([
            [],
            [],
            [],
            ['$: expected format date'],
            ['$: expected format date'],
            ['$: expected format date'],
            ['$: expected format date'],
            ['$: expected format date'],
         ])
         ->assert();

      // @ Format: date-time (RFC 3339)
      yield new Assertion(description: 'format: date-time validates RFC 3339 timestamps including year 0000, offsets, fractional seconds and UTC leap seconds')
         ->expect([
            Schema::check(['format' => 'date-time'], '2024-02-29T12:34:56Z'),
            Schema::check(['format' => 'date-time'], '0000-02-29T00:00:00Z'),
            Schema::check(['format' => 'date-time'], '2024-02-29t12:34:56.789z'),
            Schema::check(['format' => 'date-time'], '2024-06-30T23:59:60Z'),
            Schema::check(['format' => 'date-time'], '2024-06-30T00:59:60+01:00'),
            Schema::check(['format' => 'date-time'], '2024-06-30T18:59:60-05:00'),
            Schema::check(['format' => 'date-time'], '2024-06-30T12:00:00-00:00'),
            Schema::check(['format' => 'date-time'], '2024-06-30T12:00:00'),
            Schema::check(['format' => 'date-time'], '2024-06-30 12:00:00Z'),
            Schema::check(['format' => 'date-time'], '2024-06-30T12:00:60Z'),
            Schema::check(['format' => 'date-time'], '2024-06-30T23:59:60+01:00'),
            Schema::check(['format' => 'date-time'], '2023-02-29T12:00:00Z'),
            Schema::check(['format' => 'date-time'], '2024-06-30T24:00:00Z'),
            Schema::check(['format' => 'date-time'], '2024-06-30T12:60:00Z'),
            Schema::check(['format' => 'date-time'], '2024-06-30T12:00:61Z'),
            Schema::check(['format' => 'date-time'], '2024-06-30T12:00:00+24:00'),
            Schema::check(['format' => 'date-time'], '2024-06-30T12:00:00+01:60'),
            Schema::check(['format' => 'date-time'], "2024-06-30T12:00:00Z\n"),
            Schema::check(['format' => 'date-time'], "2024-06-30T12:00:00Z\0"),
         ])
         ->to->be([
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            ['$: expected format date-time'],
            ['$: expected format date-time'],
            ['$: expected format date-time'],
            ['$: expected format date-time'],
            ['$: expected format date-time'],
            ['$: expected format date-time'],
            ['$: expected format date-time'],
            ['$: expected format date-time'],
            ['$: expected format date-time'],
            ['$: expected format date-time'],
            ['$: expected format date-time'],
            ['$: expected format date-time'],
         ])
         ->assert();

      // @ Format: email, uri (incl. R1-11 raw # in fragment & uppercase V IPvFuture), ipv4, ipv6
      yield new Assertion(description: 'format: email, uri, ipv4 and ipv6 accept valid values and reject malformed, control or NUL inputs')
         ->expect([
            Schema::check(['format' => 'email'], 'dev@bootgly.com'),
            Schema::check(['format' => 'email'], "dev@bootgly.com\n"),
            Schema::check(['format' => 'email'], "dev\0@bootgly.com"),
            Schema::check(['format' => 'email'], "\"a\x01b\"@bootgly.com"),
            Schema::check(['format' => 'email'], '"a\\ b"@bootgly.com'),
            Schema::check(['format' => 'email'], 'not-an-email'),
            Schema::check(['format' => 'uri'], 'https://bootgly.com:8443/docs?a=1#top'),
            Schema::check(['format' => 'uri'], 'https://user:pass@bootgly.com/path'),
            Schema::check(['format' => 'uri'], 'http://[::1]:8080/health'),
            Schema::check(['format' => 'uri'], 'http://[v7.fe80::a]/x'),
            Schema::check(['format' => 'uri'], 'http://[V1.fe80::a]/x'),
            Schema::check(['format' => 'uri'], 'mailto:dev@bootgly.com'),
            Schema::check(['format' => 'uri'], 'urn:isbn:0451450523'),
            Schema::check(['format' => 'uri'], 'file:///etc/hosts'),
            Schema::check(['format' => 'uri'], '/relative/path'),
            Schema::check(['format' => 'uri'], 'http:'),
            Schema::check(['format' => 'uri'], 'about:'),
            Schema::check(['format' => 'uri'], 'https://'),
            Schema::check(['format' => 'uri'], 'http://:80/a'),
            Schema::check(['format' => 'uri'], 'http://user@/a'),
            Schema::check(['format' => 'uri'], 'http://bootgly.com:abc/a'),
            Schema::check(['format' => 'uri'], 'http://[::1/a'),
            Schema::check(['format' => 'uri'], 'http://[fe80::1%25eth0]/a'),
            Schema::check(['format' => 'uri'], 'https://bootgly.com/a b'),
            Schema::check(['format' => 'uri'], 'https://bootgly.com/%ZZ'),
            Schema::check(['format' => 'uri'], 'https://bootgly.com/a[0]'),
            Schema::check(['format' => 'uri'], 'https://bootgly.com/?a[0]=1'),
            Schema::check(['format' => 'uri'], 'https://bootgly.com/#a[0]'),
            Schema::check(['format' => 'uri'], 'https://bootgly.com/a#b#c'),
            Schema::check(['format' => 'uri'], "https://bootgly.com\0"),
            Schema::check(['format' => 'ipv4'], '192.0.2.1'),
            Schema::check(['format' => 'ipv4'], '256.0.0.1'),
            Schema::check(['format' => 'ipv4'], '::1'),
            Schema::check(['format' => 'ipv4'], "192.0.2.1\0"),
            Schema::check(['format' => 'ipv6'], '2001:db8::1'),
            Schema::check(['format' => 'ipv6'], '::ffff:192.0.2.1'),
            Schema::check(['format' => 'ipv6'], 'fe80::1%eth0'),
            Schema::check(['format' => 'ipv6'], '192.0.2.1'),
            Schema::check(['format' => 'ipv6'], "2001:db8::1\0"),
         ])
         ->to->be([
            [],
            ['$: expected format email'],
            ['$: expected format email'],
            ['$: expected format email'],
            ['$: expected format email'],
            ['$: expected format email'],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            ['$: expected format uri'],
            [],
            [],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            [],
            ['$: expected format ipv4'],
            ['$: expected format ipv4'],
            ['$: expected format ipv4'],
            [],
            [],
            ['$: expected format ipv6'],
            ['$: expected format ipv6'],
            ['$: expected format ipv6'],
         ])
         ->assert();

      // @ R2-02: 200 KB host & userinfo URIs never hit PREG_RECURSION_LIMIT_ERROR or invert combinators
      $hugeHostUri = 'https://' . str_repeat('a', 200_000) . '.com/ok';
      $hugeUserinfoUri = 'https://' . str_repeat('u', 200_000) . '@bootgly.com/ok';
      $hostIssues = Schema::check(['format' => 'uri'], $hugeHostUri);
      $hostPregErr = preg_last_error();
      $userinfoIssues = Schema::check(['format' => 'uri'], $hugeUserinfoUri);
      $userinfoPregErr = preg_last_error();

      yield new Assertion(description: '200 KB host and userinfo URIs validate with zero PCRE recursion errors and do not invert not/if/extract')
         ->expect([
            $hostIssues,
            $hostPregErr,
            $userinfoIssues,
            $userinfoPregErr,
            Schema::check(['not' => ['format' => 'uri']], $hugeHostUri),
            Schema::check(['if' => ['format' => 'uri'], 'then' => ['minLength' => 1], 'else' => false], $hugeUserinfoUri),
            Schema::extract(['if' => ['format' => 'uri'], 'then' => ['x-ref' => 'uri'], 'else' => ['x-ref' => 'other']], $hugeHostUri, 'x-ref'),
         ])
         ->to->be([
            [],
            PREG_NO_ERROR,
            [],
            PREG_NO_ERROR,
            ['$: must not match forbidden schema'],
            [],
            [['path' => '$', 'annotation' => 'uri', 'value' => $hugeHostUri]],
         ])
         ->assert();

      // @ R3-01: URI parser uses pure linear scanning — immune to O(N^2) PCRE backtracking even under low backtrack_limit
      $doubleHashUri = 'http://' . str_repeat('a', 1500) . '#x#y';
      $previousBacktrack = ini_get('pcre.backtrack_limit');
      ini_set('pcre.backtrack_limit', '10');
      try {
         $doubleHashIssues = Schema::check(['format' => 'uri'], $doubleHashUri);
         $doubleHashPregErr = preg_last_error();
         $validUnderLowLimit = Schema::check(['format' => 'uri'], 'https://bootgly.com/path?x=1#frag');
      }
      finally {
         if ($previousBacktrack !== false) {
            ini_set('pcre.backtrack_limit', $previousBacktrack);
         }
      }

      yield new Assertion(description: 'Long malformed URI with double fragment rejects in linear time without PCRE backtracking')
         ->expect([$doubleHashIssues, $doubleHashPregErr, $validUnderLowLimit])
         ->to->be([['$: expected format uri'], PREG_NO_ERROR, []])
         ->assert();

      // @ R4-05: complete RFC 3986 URI edge-case coverage (percent truncation, double @/colon, IPvFuture, empty port)
      yield new Assertion(description: 'RFC 3986 URI scanner validates empty IPv6 port and rejects malformed percent, authority, IPvFuture and empty host edges')
         ->expect([
            Schema::check(['format' => 'uri'], 'http://[::1]:/a'),
            Schema::check(['format' => 'uri'], ''),
            Schema::check(['format' => 'uri'], 'https://bootgly.com/%'),
            Schema::check(['format' => 'uri'], 'https://bootgly.com/%A'),
            Schema::check(['format' => 'uri'], 'https://bootgly.com/%2G'),
            Schema::check(['format' => 'uri'], 'http://a@b@c/x'),
            Schema::check(['format' => 'uri'], 'http://a:b:80/x'),
            Schema::check(['format' => 'uri'], 'http://[v.a]/x'),
            Schema::check(['format' => 'uri'], 'http://[v1.]/x'),
            Schema::check(['format' => 'uri'], 'http://[vG.a]/x'),
            Schema::check(['format' => 'uri'], 'http://[v1.a%20]/x'),
            Schema::check(['format' => 'uri'], 'http://[::1]foo/x'),
            Schema::check(['format' => 'uri'], 'http://[::1]:abc/x'),
            Schema::check(['format' => 'uri'], 'http://?q'),
            Schema::check(['format' => 'uri'], 'http://#f'),
            Schema::check(['format' => 'uri'], 'http://user:pass@:80/a'),
         ])
         ->to->be([
            [],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
            ['$: expected format uri'],
         ])
         ->assert();

      // @ T9: Formats::compile() regex cache evicts cleanly at CACHE_LIMIT (512) instead of growing unboundedly
      for ($i = 0; $i < 530; $i++) {
         Formats::compile("^t9_cache_eviction_{$i}$");
      }
      $compileVars = (new ReflectionMethod(Formats::class, 'compile'))->getStaticVariables();
      /** @var array<string,string> $patternCache */
      $patternCache = is_array($compileVars['cache'] ?? null) ? $compileVars['cache'] : [];

      yield new Assertion(description: 'T9: Formats::compile() regex cache enforces its 512-entry bound via eviction')
         ->expect([count($patternCache) > 0, count($patternCache) <= 512])
         ->to->be([true, true])
         ->assert();
   })
);
