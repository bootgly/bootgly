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
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Frame;


/**
 * C-REQ-2 & C-REQ-6 — RFC 9112 §3, RFC 9110 §9.1 / §15.5.14 and RFC 6585 §5:
 * a request head exceeding the 16 KiB cap must answer the part-specific status
 * (`414` for long URI, `501` for long valid method, `400` for malformed method,
 * `431` for oversized/excessive headers or cookies), regardless of whether the
 * head arrived complete or truncated at the cap; and unrecognized valid method
 * tokens under the cap also answer `501 Not Implemented` without `Allow`.
 */
return new Test(
   description: 'C-REQ-2 & C-REQ-6: 16 KiB head cap selects 414/431/501/400 regardless of fragmentation; unknown methods answer 501',
   test: new Assertions(Case: function (): Generator {
      $Package = new class extends TCPPackages {
         public string $rejection = '';

         public function __construct () {}

         public function reject (string $raw): void
         {
            $this->rejected = true;
            $this->rejection = $raw;
         }
      };

      $Parse = static function (string $head) use ($Package): string {
         $Package->rejected = false;
         $Package->rejection = '';
         $buf = $head;
         $Frame = Frame::parse($Package, $buf, strlen($head));

         return $Frame !== null ? 'OK' : $Package->rejection;
      };

      $r400 = "HTTP/1.1 400 Bad Request\r\n\r\n";
      $r414 = "HTTP/1.1 414 URI Too Long\r\n\r\n";
      $r431 = "HTTP/1.1 431 Request Header Fields Too Large\r\n\r\n";
      $r501 = "HTTP/1.1 501 Not Implemented\r\n\r\n";
      $host = "Host: 127.0.0.1:8080\r\n";

      // @ Complete oversized heads (> 16 KiB in one read)
      $longUrlComplete = 'GET /' . str_repeat('A', 20_000) . " HTTP/1.1\r\n{$host}\r\n";
      $midUrlOverCap = 'GET /' . str_repeat('A', 9_000) . " HTTP/1.1\r\n{$host}X-Pad: " . str_repeat('B', 8_000) . "\r\n\r\n";
      $longValComplete = "GET /spec HTTP/1.1\r\n{$host}X-Big: " . str_repeat('B', 20_000) . "\r\n\r\n";
      $longNameComplete = "GET /spec HTTP/1.1\r\n{$host}" . str_repeat('A', 20_000) . ": val\r\n\r\n";
      $manyHeaders = "GET /spec HTTP/1.1\r\n{$host}" . str_repeat("X-H: value\r\n", 2_000) . "\r\n";
      $bigCookie = "GET /spec HTTP/1.1\r\n{$host}Cookie: big=" . str_repeat('C', 20_000) . "\r\n\r\n";
      $longMethodComplete = str_repeat('A', 20_000) . " /spec HTTP/1.1\r\n{$host}\r\n";
      $longInvalidMethod = "BAD\x00" . str_repeat('A', 20_000) . " /spec HTTP/1.1\r\n{$host}\r\n";

      // @ Fragmented prefix (16384 bytes, no `\r\n\r\n` yet) — must produce identical statuses
      $longUrlFrag = substr($longUrlComplete, 0, 16384);
      $longValFrag = substr($longValComplete, 0, 16384);
      $longNameFrag = substr($longNameComplete, 0, 16384);
      $manyHeadersFrag = substr($manyHeaders, 0, 16384);
      $longMethodFrag = substr($longMethodComplete, 0, 16384);
      $longInvalidMethodFrag = substr($longInvalidMethod, 0, 16384);

      yield new Assertion(
         description: 'Oversized heads answer 414/431/501/400 identically whether complete or fragmented at 16 KiB',
      )
         ->expect([
            'url_complete' => $Parse($longUrlComplete),
            'url_frag' => $Parse($longUrlFrag),
            'url_9k_in_oversized_head' => $Parse($midUrlOverCap),
            'header_value_complete' => $Parse($longValComplete),
            'header_value_frag' => $Parse($longValFrag),
            'header_name_complete' => $Parse($longNameComplete),
            'header_name_frag' => $Parse($longNameFrag),
            'many_headers_complete' => $Parse($manyHeaders),
            'many_headers_frag' => $Parse($manyHeadersFrag),
            'big_cookie' => $Parse($bigCookie),
            'method_complete' => $Parse($longMethodComplete),
            'method_frag' => $Parse($longMethodFrag),
            'invalid_method_complete' => $Parse($longInvalidMethod),
            'invalid_method_frag' => $Parse($longInvalidMethodFrag),
         ])
         ->to->be([
            'url_complete' => $r414,
            'url_frag' => $r414,
            'url_9k_in_oversized_head' => $r414,
            'header_value_complete' => $r431,
            'header_value_frag' => $r431,
            'header_name_complete' => $r431,
            'header_name_frag' => $r431,
            'many_headers_complete' => $r431,
            'many_headers_frag' => $r431,
            'big_cookie' => $r431,
            'method_complete' => $r501,
            'method_frag' => $r501,
            'invalid_method_complete' => $r400,
            'invalid_method_frag' => $r400,
         ])
         ->assert();

      // @ Unknown methods under 16 KiB → 501 (no Allow); malformed method token → 400
      yield new Assertion(
         description: 'Unknown valid method tokens under 16 KiB answer 501; malformed method tokens answer 400',
      )
         ->expect([
            'propfind' => $Parse("PROPFIND /spec HTTP/1.1\r\n{$host}\r\n"),
            'xget' => $Parse("XGET /spec HTTP/1.1\r\n{$host}\r\n"),
            'lowercase_get' => $Parse("get /spec HTTP/1.1\r\n{$host}\r\n"),
            'method_9k' => $Parse(str_repeat('A', 9_000) . " /spec HTTP/1.1\r\n{$host}\r\n"),
            'malformed_bare_cr' => $Parse("\rGET /spec HTTP/1.1\r\n{$host}\r\n"),
            'malformed_paren' => $Parse("G(ET /spec HTTP/1.1\r\n{$host}\r\n"),
         ])
         ->to->be([
            'propfind' => $r501,
            'xget' => $r501,
            'lowercase_get' => $r501,
            'method_9k' => $r501,
            'malformed_bare_cr' => $r400,
            'malformed_paren' => $r400,
         ])
         ->assert();
   })
);
