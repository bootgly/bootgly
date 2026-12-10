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
 * C-REQ-7 — RFC 9112 §6.1 / §6.3 / §5.2 and RFC 9110 §5.6.1.2: parse
 * `Transfer-Encoding` as a comma-separated list, ignore a bounded number of
 * empty list elements, reject non-final / empty / repeated / parameterized
 * `chunked` with `400`, and defer `501` for an unsupported coding preceding a
 * final `chunked` (`gzip, chunked`) until after the header scan so `obs-fold`
 * and `TE+CL` conflicts always answer `400`.
 */
return new Test(
   description: 'C-REQ-7: Transfer-Encoding list parsing, 400 vs 501 status selection, and TE+CL / obs-fold precedence',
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

         return $Frame !== null ? ($Frame->chunked ? 'CHUNKED' : 'OK') : $Package->rejection;
      };

      $bad400 = "HTTP/1.1 400 Bad Request\r\n\r\n";
      $not501 = "HTTP/1.1 501 Not Implemented\r\n\r\n";
      $pre = "POST /spec HTTP/1.1\r\nHost: 127.0.0.1:8080\r\n";

      // @ Cases that MUST answer 400 (with and without Content-Length)
      $cases400 = [
         'not_final_chunked' => "{$pre}Transfer-Encoding: chunked, gzip\r\n\r\n",
         'gzip_only' => "{$pre}Transfer-Encoding: gzip\r\n\r\n",
         'identity_only' => "{$pre}Transfer-Encoding: identity\r\n\r\n",
         'empty_value' => "{$pre}Transfer-Encoding: \r\n\r\n",
         'empty_value_with_cl' => "{$pre}Transfer-Encoding: \r\nContent-Length: 5\r\n\r\n",
         'double_chunked' => "{$pre}Transfer-Encoding: chunked, chunked\r\n\r\n",
         'double_chunked_with_cl' => "{$pre}Transfer-Encoding: chunked, chunked\r\nContent-Length: 5\r\n\r\n",
         'chunked_with_params' => "{$pre}Transfer-Encoding: chunked;ext=val\r\n\r\n",
         'chunked_with_params_cl' => "{$pre}Transfer-Encoding: chunked;ext=val\r\nContent-Length: 5\r\n\r\n",
         'obs_fold_empty_first' => "{$pre}Transfer-Encoding:\r\n chunked\r\nContent-Length: 5\r\n\r\n",
         'obs_fold_after_gzip_chunked' => "{$pre}Transfer-Encoding: gzip, chunked\r\n continued\r\n\r\n",
         'leading_comma_with_cl' => "{$pre}Transfer-Encoding: , chunked\r\nContent-Length: 5\r\n\r\n",
         'trailing_comma_with_cl' => "{$pre}Transfer-Encoding: chunked,\r\nContent-Length: 5\r\n\r\n",
         'gzip_chunked_with_cl' => "{$pre}Transfer-Encoding: gzip, chunked\r\nContent-Length: 5\r\n\r\n",
         'excessive_empty_commas' => "{$pre}Transfer-Encoding: " . str_repeat(',', 20) . "chunked\r\n\r\n",
      ];
      $got400 = [];
      $exp400 = [];
      foreach ($cases400 as $label => $wire) {
         $got400[$label] = $Parse($wire);
         $exp400[$label] = $bad400;
      }

      yield new Assertion(
         description: 'Malformed TE lists, non-final chunked, obs-fold, and TE+CL conflicts all answer 400',
      )
         ->expect($got400)
         ->to->be($exp400)
         ->assert();

      // @ Unsupported coding preceding final chunked (without CL) → 501; valid empty-element lists → CHUNKED
      yield new Assertion(
         description: 'Unsupported coding before final chunked answers 501; valid empty-element chunked lists succeed',
      )
         ->expect([
            'gzip_chunked' => $Parse("{$pre}Transfer-Encoding: gzip, chunked\r\n\r\n"),
            'plain_chunked' => $Parse("{$pre}Transfer-Encoding: chunked\r\n\r\n"),
            'mixed_case_chunked' => $Parse("{$pre}Transfer-Encoding: Chunked\r\n\r\n"),
            'leading_comma' => $Parse("{$pre}Transfer-Encoding: , chunked\r\n\r\n"),
            'trailing_comma' => $Parse("{$pre}Transfer-Encoding: chunked,\r\n\r\n"),
         ])
         ->to->be([
            'gzip_chunked' => $not501,
            'plain_chunked' => 'CHUNKED',
            'mixed_case_chunked' => 'CHUNKED',
            'leading_comma' => 'CHUNKED',
            'trailing_comma' => 'CHUNKED',
         ])
         ->assert();
   })
);
