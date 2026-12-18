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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Header;


/**
 * H-HSC-17 — Defense-in-depth bounds on lazy header parsers:
 * (A) `Cookies::build()` parses with linear string scanning (no regex) and
 *     caps total parsed pairs at 256 across single or multiple `Cookie` lines
 *     while preserving whitespace trimming, empty-segment skipping, bare keys,
 *     and `=` inside values (CVE-2025-58186);
 * (B) `Request::negotiate()` bounds scanned/sorted entries at 64 across all
 *     `Accept*` headers — comma-separated and comma-less alike — while keeping
 *     q-value ordering, `q=0` exclusions, and `q > 1.0` clamping (CVE-2020-27223).
 */
return new Test(
   description: 'H-HSC-17: Cookies::build() caps pairs at 256 without regex and Request::negotiate() caps entries at 64',
   test: new Assertions(Case: function (): Generator {
      // @ A1) Single Cookie header with 1,000 pairs -> capped at 256
      $pairs = [];
      for ($i = 0; $i < 1000; $i++) {
         $pairs[] = "k{$i}=v{$i}";
      }
      $Header1 = new Header;
      $Header1->define("Host: localhost\r\nCookie: " . implode('; ', $pairs) . "\r\n");
      $Header1->build();
      $single = $Header1->Cookies->cookies;
      $singleCount = count($single[0] ?? []);
      $singleFirst = $Header1->Cookies->get('k0');
      $singleLastKept = $Header1->Cookies->get('k255');
      $singleDropped = $Header1->Cookies->get('k256');

      // @ A2) Multi-line Cookie headers: 10 lines x 40 pairs = 400 -> capped at 256 total
      $rawLines = "Host: localhost\r\n";
      for ($l = 0; $l < 10; $l++) {
         $linePairs = [];
         for ($j = 0; $j < 40; $j++) {
            $linePairs[] = "l{$l}_{$j}=1";
         }
         $rawLines .= 'Cookie: ' . implode(';', $linePairs) . "\r\n";
      }
      $Header2 = new Header;
      $Header2->define($rawLines);
      $Header2->build();
      $multi = $Header2->Cookies->cookies;
      $multiTotal = 0;
      foreach ($multi as $bucket) {
         $multiTotal += count($bucket);
      }

      // @ A2b) Non-list Cookie array adopted via Header::adopt() normalizes cleanly
      $HeaderNonList = new Header;
      $HeaderNonList->adopt(['host' => 'localhost', 'cookie' => [2 => 'a=1', 5 => 'b=2']]);
      $nonListCookies = $HeaderNonList->Cookies->cookies;

      // @ A2c) Cold OPcache tracing-JIT regression guard (PHP-7 #1): warming
      //        single-line Cookie headers before a multi-line request in a fresh
      //        tracing-JIT process must never drop subsequent Cookie lines.
      $coldJitMulti = [256, 7];
      if (extension_loaded('Zend OPcache') && function_exists('proc_open')) {
         $probeCode = <<<'PHP'
define('BOOTGLY_WORKING_BASE', getcwd());
define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);
require 'autoboot.php';
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Header;
for ($i = 0; $i < 100; $i++) {
   $Warm = new Header;
   $Warm->define("Host: localhost\r\nCookie: a=1; b=2; c=3\r\n");
   $Warm->build();
   $_ = $Warm->Cookies->cookies;
}
$raw = "Host: localhost\r\n";
for ($l = 0; $l < 10; $l++) {
   $lp = [];
   for ($j = 0; $j < 40; $j++) {
      $lp[] = "l{$l}_{$j}=1";
   }
   $raw .= 'Cookie: ' . implode(';', $lp) . "\r\n";
}
$Multi = new Header;
$Multi->define($raw);
$Multi->build();
$buckets = $Multi->Cookies->cookies;
$total = 0;
foreach ($buckets as $bucket) {
   $total += count($bucket);
}
echo json_encode([$total, count($buckets)]);
PHP;
         $cmd = [
            PHP_BINARY,
            '-d', 'display_errors=0',
            '-d', 'display_startup_errors=0',
            '-d', 'opcache.enable=1',
            '-d', 'opcache.enable_cli=1',
            '-d', 'opcache.jit=tracing',
            '-d', 'opcache.jit_buffer_size=64M',
            '-r', $probeCode,
         ];
         $pipes = [];
         $Proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, BOOTGLY_ROOT_BASE);
         if (is_resource($Proc)) {
            fclose($pipes[0]);
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($Proc);
            $decoded = $status === 0 && is_string($out) ? json_decode($out, true) : null;
            $coldJitMulti = is_array($decoded) ? $decoded : [$status, $out, $err];
         }
         else {
            $coldJitMulti = ['proc_open_failed'];
         }
      }

      // @ A3) Edge-case parity: whitespace, empty segments, bare keys, '=' inside value, empty key skipped
      $Header3 = new Header;
      $Header3->define("Host: localhost\r\nCookie:  ;; a = 1 ; tok=x=y=z ; bare ; =ignored ; b=2 ;;\r\n");
      $Header3->build();
      $edge = $Header3->Cookies->cookies;

      // @ A4) Degenerate semicolon and empty-key runs stay bounded (L3)
      $Header4 = new Header;
      $Header4->define("Host: localhost\r\nCookie: " . str_repeat(';', 16_000) . "\r\n");
      $Header4->build();
      $semiOnly = $Header4->Cookies->cookies;

      $Header5 = new Header;
      $Header5->define("Host: localhost\r\nCookie: " . str_repeat('=;', 600) . "tail=1\r\n");
      $Header5->build();
      $emptyKeyFlood = $Header5->Cookies->cookies;

      // @ B1) Accept-Language with 600 entries -> capped at 64, preserves q ordering & exclusions
      $langEntries = ['de;q=0', 'fr;q=2.5', 'es;q=0.4', 'pt-BR;q=0.9'];
      for ($i = 0; $i < 596; $i++) {
         $langEntries[] = sprintf('en-%x;q=0.%d', $i, ($i % 8) + 1);
      }
      $ReqLang = new Request;
      $ReqLang->Header->define("Host: localhost\r\nAccept-Language: " . implode(',', $langEntries) . "\r\n");
      $ReqLang->Header->build();
      $langs = $ReqLang->negotiate(Request::ACCEPTS_LANGUAGES);
      $exclusions = $ReqLang->exclusions;
      // 64 entries scanned: 1 excluded ('de') + 63 accepted; 'fr' (clamped to 1.0) sorts first, then 'pt-BR' (0.9)
      $langTotal = count($langs) + count($exclusions);
      $langTop = array_slice($langs, 0, 2);

      // @ B2) Accept / Accept-Charset / Accept-Encoding with 300 entries each -> capped at 64
      $typeEntries = [];
      $charsetEntries = [];
      $encEntries = [];
      for ($i = 0; $i < 300; $i++) {
         $typeEntries[] = "application/x-t{$i};q=0.5";
         $charsetEntries[] = "utf-{$i};q=0.5";
         $encEntries[] = "enc{$i};q=0.5";
      }
      $ReqOther = new Request;
      $ReqOther->Header->define(
         "Host: localhost\r\n"
         . 'Accept: ' . implode(',', $typeEntries) . "\r\n"
         . 'Accept-Charset: ' . implode(',', $charsetEntries) . "\r\n"
         . 'Accept-Encoding: ' . implode(',', $encEntries) . "\r\n"
      );
      $ReqOther->Header->build();
      $typesCount = count($ReqOther->negotiate(Request::ACCEPTS_TYPES));
      $charsetsCount = count($ReqOther->negotiate(Request::ACCEPTS_CHARSETS));
      $encodingsCount = count($ReqOther->negotiate(Request::ACCEPTS_ENCODINGS));

      // @ B3) Comma-less space-separated bomb (500 tokens) -> still capped at 64
      $tokens = [];
      for ($i = 0; $i < 500; $i++) {
         $tokens[] = sprintf('en-%x', $i);
      }
      $ReqNoComma = new Request;
      $ReqNoComma->Header->define("Host: localhost\r\nAccept-Language: " . implode(' ', $tokens) . "\r\n");
      $ReqNoComma->Header->build();
      $noCommaCount = count($ReqNoComma->negotiate(Request::ACCEPTS_LANGUAGES));

      // @ B4) 8,000-subtag and 17-subtag Accept-Language tags are dropped (never truncated
      //       into shorter prefixes that would silently broaden `;q=0` exclusions, H-LANG-1)
      $ReqSubtags = new Request;
      $ReqSubtags->Header->define("Host: localhost\r\nAccept-Language: a" . str_repeat('-a', 7999) . "\r\n");
      $ReqSubtags->Header->build();
      $subtagResult = $ReqSubtags->negotiate(Request::ACCEPTS_LANGUAGES);

      $tag16 = implode('-', array_fill(0, 16, 'ab'));
      $tag17 = "{$tag16}-cd";
      $ReqOver17 = new Request;
      $ReqOver17->Header->define("Host: localhost\r\nAccept-Language: {$tag17};q=0, {$tag16};q=0.8\r\n");
      $ReqOver17->Header->build();
      $over17Accepted = $ReqOver17->negotiate(Request::ACCEPTS_LANGUAGES);
      $over17Excluded = $ReqOver17->exclusions;

      // @ B5) Valid 9..16-subtag BCP 47 language tags are preserved whole with `;q=...` attached
      //       (zero refusal inversion on `;q=0` and zero truncation below Locales::MAX_SUBTAGS)
      $ReqLongRefuse = new Request;
      $ReqLongRefuse->Header->define(
         "Host: localhost\r\nAccept-Language: de-Latn-DE-1996-u-co-phonebk-x-priv;q=0, fr;q=0.9\r\n"
      );
      $ReqLongRefuse->Header->build();
      $longRefuseAccepted = $ReqLongRefuse->negotiate(Request::ACCEPTS_LANGUAGES);
      $longRefuseExcluded = $ReqLongRefuse->exclusions;

      $ReqLongOrder = new Request;
      $ReqLongOrder->Header->define(
         "Host: localhost\r\nAccept-Language: en-US-u-ca-gregory-cu-usd-fw-mon-hc-h24-tz-usnyc;q=0.2, fr;q=0.9\r\n"
      );
      $ReqLongOrder->Header->build();
      $longOrderAccepted = $ReqLongOrder->negotiate(Request::ACCEPTS_LANGUAGES);

      yield new Assertion(
         description: 'Cookies::build() caps single/multi-line cookies and degenerate runs with full edge parity; Request::negotiate() caps entries at 64, preserves 1..16-subtag BCP 47 tags whole, and drops >16-subtag tags without prefix truncation',
      )
         ->expect([
            'single_count' => $singleCount,
            'single_first' => $singleFirst,
            'single_last_kept' => $singleLastKept,
            'single_dropped' => $singleDropped,
            'multi_total' => $multiTotal,
            'multi_buckets' => count($multi),
            'non_list_cookies' => $nonListCookies,
            'cold_jit_multi' => $coldJitMulti,
            'edge' => $edge,
            'semi_only' => $semiOnly,
            'empty_key_flood' => $emptyKeyFlood,
            'lang_total' => $langTotal,
            'lang_exclusions' => $exclusions,
            'lang_top' => $langTop,
            'types_count' => $typesCount,
            'charsets_count' => $charsetsCount,
            'encodings_count' => $encodingsCount,
            'nocomma_count' => $noCommaCount,
            'subtags_bomb_dropped' => $subtagResult,
            'over17_accepted' => $over17Accepted,
            'over17_excluded' => $over17Excluded,
            'long_refuse_accepted' => $longRefuseAccepted,
            'long_refuse_excluded' => $longRefuseExcluded,
            'long_order_accepted' => $longOrderAccepted,
         ])
         ->to->be([
            'single_count' => 256,
            'single_first' => 'v0',
            'single_last_kept' => 'v255',
            'single_dropped' => '',
            'multi_total' => 256,
            'multi_buckets' => 7,
            'non_list_cookies' => [['a' => '1'], ['b' => '2']],
            'cold_jit_multi' => [256, 7],
            'edge' => [['a' => '1', 'tok' => 'x=y=z', 'bare' => '', 'b' => '2']],
            'semi_only' => [],
            'empty_key_flood' => [],
            'lang_total' => 64,
            'lang_exclusions' => ['de'],
            'lang_top' => ['fr', 'pt-BR'],
            'types_count' => 64,
            'charsets_count' => 64,
            'encodings_count' => 64,
            'nocomma_count' => 64,
            'subtags_bomb_dropped' => [],
            'over17_accepted' => [$tag16],
            'over17_excluded' => [],
            'long_refuse_accepted' => ['fr'],
            'long_refuse_excluded' => ['de-Latn-DE-1996-u-co-phonebk-x-priv'],
            'long_order_accepted' => ['fr', 'en-US-u-ca-gregory-cu-usd-fw-mon-hc-h24-tz-usnyc'],
         ])
         ->assert();
   }),
);
