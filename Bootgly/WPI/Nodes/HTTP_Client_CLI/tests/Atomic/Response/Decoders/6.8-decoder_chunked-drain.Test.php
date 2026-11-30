<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response\Decoders\Decoder_Chunked;


// ? HCLI-32 — a chunked body that never completed is drained as decoded bytes:
//   the complete chunks plus the received part of the current one, never the
//   chunk framing; a size line not yet ended or invalid adds nothing; the
//   decoder is empty afterwards.
return new Test(
   description: 'It should drain the decoded bytes of an incomplete chunked body',
   test: function () {
      // ! Feed, decode what can be decoded, then drain
      $Drain = static function (string $bytes, bool $decode = true): string {
         $Decoder = new Decoder_Chunked;
         $Decoder->init();
         $Decoder->feed($bytes);
         if ($decode) {
            $Decoder->decode('', 0, 'GET');
         }

         return $Decoder->drain()['body'] . '|' . $Decoder->drain()['body'];
      };

      $Cases = [
         'complete chunks only' => ["5\r\nhello\r\n6\r\n world\r\n", 'hello world|'],
         'a chunk cut off in its data' => ["5\r\nhello\r\n6\r\n wo", 'hello wo|'],
         'a chunk cut off before its CRLF' => ["5\r\nhello\r\n6\r\n world", 'hello world|'],
         'a size line not yet ended' => ["5\r\nhello\r\n6", 'hello|'],
         'a size line with an extension' => ["5\r\nhello\r\n6 ;x=y\r\n wo", 'hello wo|'],
         'a size line refused by decode' => ["5\r\nhello\r\nzz\r\nabc", '|'],
         'nothing yet' => ['', '|'],
         // ! Drained before any decode: the size line is checked by drain itself
         'undecoded: a valid size line' => ["6\r\n wo", ' wo|', false],
         'undecoded: a non-hex size line' => ["zz\r\nabc", '|', false],
         'undecoded: a signed size line' => ["-3\r\nabc", '|', false],
         'undecoded: a zero size line' => ["0\r\nabc", '|', false],
         'undecoded: an empty size line' => ["\r\nabc", '|', false],
      ];
      // @@
      foreach ($Cases as $case => $Case) {
         [$bytes, $expected] = $Case;
         $drained = $Drain($bytes, $Case[2] ?? true);
         yield assert(
            assertion: $drained === $expected,
            description: "{$case}: " . json_encode($drained)
         );
      }
   }
);
