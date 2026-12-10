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
 * C-REQ-4 — RFC 9112 §2.2 / §2.3 / §3.2: malformed HTTP-version tokens, spaces
 * inside the request-target, trailing whitespace on the request-line, and bare
 * CR line endings must be answered `400 Bad Request`, reserving `505 HTTP
 * Version Not Supported` strictly for well-formed `HTTP/DIGIT.DIGIT` versions
 * that the server does not implement.
 */
return new Test(
   description: 'C-REQ-4: malformed request-line version and bare CR answer 400; valid unsupported versions stay 505',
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

      $bad400 = "HTTP/1.1 400 Bad Request\r\n\r\n";
      $ver505 = "HTTP/1.1 505 HTTP Version Not Supported\r\n\r\n";

      // @ All six Http11Probe failures + extra malformed variants → 400
      $cases400 = [
         'cr_only_line_ending' => "GET /spec HTTP/1.1\rHost: 127.0.0.1:8080\r\n\r\n",
         'cr_only_in_header_value' => "GET /spec HTTP/1.1\r\nHost: 127.0.0.1:8080\rX-A: b\r\n\r\n",
         'cr_only_in_header_name' => "GET /spec HTTP/1.1\r\n\rHost: 127.0.0.1:8080\r\n\r\n",
         'cr_only_trailing_value' => "GET /spec HTTP/1.1\r\nHost: 127.0.0.1:8080\r\r\n\r\n",
         'cr_only_in_uri' => "GET /sp\rec HTTP/1.1\r\nHost: 127.0.0.1:8080\r\n\r\n",
         'version_missing_minor' => "GET /spec HTTP/1\r\nHost: 127.0.0.1:8080\r\n\r\n",
         'version_leading_zeros' => "GET /spec HTTP/01.01\r\nHost: 127.0.0.1:8080\r\n\r\n",
         'version_whitespace' => "GET /spec HTTP/ 1.1\r\nHost: 127.0.0.1:8080\r\n\r\n",
         'version_lowercase' => "GET / http/1.1\r\nHost: 127.0.0.1:8080\r\n\r\n",
         'version_mixed_case' => "GET / Http/1.1\r\nHost: 127.0.0.1:8080\r\n\r\n",
         'version_two_digit_major' => "GET / HTTP/11.1\r\nHost: 127.0.0.1:8080\r\n\r\n",
         'version_trailing_garbage' => "GET / HTTP/1.1x\r\nHost: 127.0.0.1:8080\r\n\r\n",
         'version_trailing_space' => "GET / HTTP/1.1 \r\nHost: 127.0.0.1:8080\r\n\r\n",
         'space_in_target' => "GET /pa th HTTP/1.1\r\nHost: 127.0.0.1:8080\r\n\r\n",
      ];
      $got400 = [];
      $exp400 = [];
      foreach ($cases400 as $label => $wire) {
         $got400[$label] = $Parse($wire);
         $exp400[$label] = $bad400;
      }

      yield new Assertion(
         description: 'Malformed HTTP-version tokens, space in target, and bare CR all answer 400',
      )
         ->expect($got400)
         ->to->be($exp400)
         ->assert();

      // @ Controls: well-formed unsupported versions stay 505; HTTP/1.1 and HTTP/1.0 stay OK
      yield new Assertion(
         description: 'Well-formed unsupported HTTP versions keep 505; HTTP/1.1 and HTTP/1.0 pass',
      )
         ->expect([
            'http99' => $Parse("GET /spec HTTP/9.9\r\nHost: localhost\r\n\r\n"),
            'http20' => $Parse("GET /spec HTTP/2.0\r\nHost: localhost\r\n\r\n"),
            'http11' => $Parse("GET /spec HTTP/1.1\r\nHost: localhost\r\n\r\n"),
            'http10' => $Parse("GET /spec HTTP/1.0\r\n\r\n"),
         ])
         ->to->be([
            'http99' => $ver505,
            'http20' => $ver505,
            'http11' => 'OK',
            'http10' => 'OK',
         ])
         ->assert();
   })
);
