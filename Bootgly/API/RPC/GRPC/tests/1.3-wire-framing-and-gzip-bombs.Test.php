<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\GRPC\Tests;


use function assert;
use function bin2hex;
use function function_exists;
use function gzencode;
use function hex2bin;
use function hrtime;
use function memory_get_usage;
use function pack;
use function restore_error_handler;
use function set_error_handler;
use function str_repeat;
use function strlen;
use function substr;
use InvalidArgumentException;
use ReflectionParameter;
use SensitiveParameter;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Status;
use Bootgly\API\RPC\GRPC\Wire;


return new Test(
   description: 'gRPC Wire 5-byte LPM framing, cursor extract, multi-byte length decoding and gzip bomb guards',
   test: function () {
      // # Wire::accept() content-type matching
      $validCT = [
         'application/grpc',
         'application/grpc+proto',
         'application/grpc+json',
         'APPLICATION/GRPC',
         'APPLICATION/GRPC+PROTO',
         'application/grpc; charset=utf-8',
         'application/grpc+proto;charset=utf-8',
         'application/grpc ; timeout=5',
      ];
      $invalidCT = [
         '',
         'text/plain',
         'application/json',
         'application/grpc+',
         'application/grpc-web',
         'application/grpc2',
         'application/grpc+bad/subtype',
         'application/grpc+bad space',
         "application/grpc; foo=bar\r\nX-Inject: 1",
         "application/grpc\x00",
      ];
      $ctOk = true;
      foreach ($validCT as $ct) {
         if (Wire::accept($ct) === false) {
            $ctOk = false;
            break;
         }
      }
      foreach ($invalidCT as $ct) {
         if (Wire::accept($ct) === true) {
            $ctOk = false;
            break;
         }
      }
      yield assert(
         assertion: $ctOk === true,
         description: 'Wire::accept() matches application/grpc(+subtype) with optional params and rejects invalid values'
      );

      // # Uncompressed pack/unpack (empty + 4B GetSum + 65,600B > 2^16 + exact maxSize boundary)
      $emptyFrame = Wire::pack('');
      $getSumPayload = "\x08\x01\x10\x02"; // SumRequest{a: 1, b: 2}
      $getSumFrame = Wire::pack($getSumPayload);
      $exactMax = Wire::pack('abcd', maxSize: 4);
      $largePayload = str_repeat('Z', 65_600); // > 2^16 (tests high-order uint32 length bytes)
      $largeFrame = Wire::pack($largePayload);
      $largeBuf = $largeFrame;

      yield assert(
         assertion: $emptyFrame === "\x00\x00\x00\x00\x00"
            && Wire::unpack($emptyFrame) === ''
            && bin2hex($getSumFrame) === '000000000408011002'
            && Wire::unpack($getSumFrame) === $getSumPayload
            && Wire::unpack($exactMax, maxSize: 4) === 'abcd'
            && Wire::unpack($largeFrame) === $largePayload
            && Wire::extract($largeBuf) === $largePayload
            && $largeBuf === '',
         description: 'Wire::pack()/unpack()/extract() round-trip empty, 4-byte GetSum, 65,600-byte (>2^16) and exact maxSize frames'
      );

      // # Negative maxSize and oversize pack/unpack rejections
      $negRejected = false;
      try {
         Wire::pack('a', maxSize: -1);
      }
      catch (InvalidArgumentException) {
         $negRejected = true;
      }

      $packOversize = null;
      try {
         Wire::pack('abcde', maxSize: 4);
      }
      catch (Status $Status) {
         $packOversize = $Status->Code;
      }

      $unpackOversize = null;
      try {
         Wire::unpack($getSumFrame, maxSize: 3);
      }
      catch (Status $Status) {
         $unpackOversize = $Status->Code;
      }

      yield assert(
         assertion: $negRejected === true
            && $packOversize === Codes::ResourceExhausted
            && $unpackOversize === Codes::ResourceExhausted,
         description: 'Wire::pack()/unpack() enforce maxSize with Status(ResourceExhausted) and reject negative caps'
      );

      // # Malformed frames and encoding contract checks on unpack/pack
      $malformedFrames = [
         '',
         "\x00\x00\x00\x00",                    // 4 bytes (< 5)
         "\x02\x00\x00\x00\x00",                // invalid flag 2
         "\xFF\x00\x00\x00\x00",                // invalid flag 255
         "\x00\x00\x00\x00\x05abc",             // truncated body
         "\x00\x00\x00\x00\x01aEXTRA",          // trailing bytes
         "\x01\x00\x00\x00\x00",                // empty compressed payload
      ];
      $malformedOk = true;
      foreach ($malformedFrames as $badFrame) {
         try {
            Wire::unpack($badFrame, encoding: Wire::ENCODING_GZIP);
            $malformedOk = false;
            break;
         }
         catch (Status $Status) {
            if ($Status->Code !== Codes::Internal) {
               $malformedOk = false;
               break;
            }
         }
      }

      // Flag=1 without negotiated encoding or with identity => Internal; unknown encoding => Unimplemented
      $flagNoEnc = null;
      try {
         Wire::unpack("\x01\x00\x00\x00\x01x", encoding: null);
      }
      catch (Status $Status) {
         $flagNoEnc = $Status->Code;
      }

      $flagIdentity = null;
      try {
         Wire::unpack("\x01\x00\x00\x00\x01x", encoding: Wire::ENCODING_IDENTITY);
      }
      catch (Status $Status) {
         $flagIdentity = $Status->Code;
      }

      $flagUnknown = null;
      try {
         Wire::unpack("\x01\x00\x00\x00\x01x", encoding: 'snappy');
      }
      catch (Status $Status) {
         $flagUnknown = $Status->Code;
      }

      $packUnknown = null;
      try {
         Wire::pack('hello', compressed: true, encoding: 'snappy');
      }
      catch (Status $Status) {
         $packUnknown = $Status->Code;
      }

      yield assert(
         assertion: $malformedOk === true
            && $flagNoEnc === Codes::Internal
            && $flagIdentity === Codes::Internal
            && $flagUnknown === Codes::Unimplemented
            && $packUnknown === Codes::Unimplemented,
         description: 'Wire rejects malformed LPM frames with Internal and unknown compression encodings with Unimplemented'
      );

      // # Streaming incremental Wire::extract() across byte-by-byte trickle + coalesced tail slicing (legacy & cursor)
      $stream = Wire::pack('first') . Wire::pack('') . Wire::pack('third-payload');
      $buffer = '';
      $extracted = [];
      $len = strlen($stream);
      for ($i = 0; $i < $len; $i++) {
         $buffer .= $stream[$i];
         while (($msg = Wire::extract($buffer)) !== null) {
            $extracted[] = $msg;
         }
      }

      // Coalesced multi-frame tail slicing — legacy 3-arg mode
      $thirdFrame = Wire::pack('ccc');
      $legacyTail = Wire::pack('a') . Wire::pack('b') . substr($thirdFrame, 0, 6);
      $legacyFirst = Wire::extract($legacyTail);
      $legacySecond = Wire::extract($legacyTail);
      $legacyPartial = Wire::extract($legacyTail);
      $legacyTailAfterPartial = $legacyTail;
      $legacyTail .= substr($thirdFrame, 6);
      $legacyThird = Wire::extract($legacyTail);

      // Coalesced multi-frame tail slicing — cursor mode
      $cursorBuf = Wire::pack('a') . Wire::pack('b') . substr($thirdFrame, 0, 6);
      $cursorOffset = 0;
      $cursorFirst = Wire::extract($cursorBuf, offset: $cursorOffset);
      $cursorSecond = Wire::extract($cursorBuf, offset: $cursorOffset);
      $cursorPartial = Wire::extract($cursorBuf, offset: $cursorOffset);
      $cursorOffsetAfterPartial = $cursorOffset;
      $cursorBuf .= substr($thirdFrame, 6);
      $cursorThird = Wire::extract($cursorBuf, offset: $cursorOffset);

      // Fail-fast on 5-byte oversize header (including high-order byte 1 = 0x01 => 16 MiB) BEFORE payload arrives
      $oversize16m = "\x00\x01\x00\x00\x00";
      $oversize16mOffset = 0;
      $fastOversize16m = null;
      try {
         Wire::extract($oversize16m, offset: $oversize16mOffset);
      }
      catch (Status $Status) {
         $fastOversize16m = $Status->Code;
      }

      // Fail-fast on invalid flag byte > 1 leaves buffer & offset intact
      $badFlagHeader = "\x02\x00\x00\x00\x10";
      $badFlagOffset = 0;
      $fastBadFlag = null;
      try {
         Wire::extract($badFlagHeader, offset: $badFlagOffset);
      }
      catch (Status $Status) {
         $fastBadFlag = $Status->Code;
      }

      // Out-of-bounds cursor offset rejected
      $oobRejected = false;
      $badOffset = -1;
      try {
         Wire::extract($buffer, offset: $badOffset);
      }
      catch (InvalidArgumentException) {
         $oobRejected = true;
      }

      yield assert(
         assertion: $extracted === ['first', '', 'third-payload']
            && $buffer === ''
            && $legacyFirst === 'a' && $legacySecond === 'b' && $legacyPartial === null
            && $legacyTailAfterPartial === substr($thirdFrame, 0, 6)
            && $legacyThird === 'ccc' && $legacyTail === ''
            && $cursorFirst === 'a' && $cursorSecond === 'b' && $cursorPartial === null
            && $cursorOffsetAfterPartial === 12
            && $cursorThird === 'ccc' && $cursorBuf === '' && $cursorOffset === 0
            && $fastOversize16m === Codes::ResourceExhausted && $oversize16m === "\x00\x01\x00\x00\x00" && $oversize16mOffset === 0
            && $fastBadFlag === Codes::Internal && $badFlagHeader === "\x02\x00\x00\x00\x10" && $badFlagOffset === 0
            && $oobRejected === true,
         description: 'Wire::extract() handles trickled streams, coalesced tail slicing (legacy & cursor), and fail-fast headers'
      );

      // # Linear amortized O(N) cursor extraction scaling (5,000 x 69B frames < 50 ms)
      $oneFrame69 = Wire::pack(str_repeat('x', 64)); // 5 + 64 = 69 bytes
      $coalesced5k = str_repeat($oneFrame69, 5_000);
      $scanOffset = 0;
      $drained = 0;
      $t0 = hrtime(true);
      while (($item = Wire::extract($coalesced5k, offset: $scanOffset)) !== null) {
         $drained++;
      }
      $elapsedMs = (hrtime(true) - $t0) / 1e6;

      yield assert(
         assertion: $drained === 5_000
            && $coalesced5k === ''
            && $scanOffset === 0
            && $elapsedMs < 50.0,
         description: 'Wire::extract() with cursor drains 5,000 coalesced 69B frames in amortized O(N) (< 50 ms)'
      );

      // # Gzip compression & decompression bomb protection (or clean Unimplemented under no-zlib)
      if (function_exists('gzencode') === false || function_exists('inflate_init') === false) {
         $noZlibPack = null;
         try {
            Wire::pack('hello', compressed: true, encoding: Wire::ENCODING_GZIP);
         }
         catch (Status $Status) {
            $noZlibPack = $Status->Code;
         }

         $staticGzip = (string) hex2bin('1f8b0800000000000003cb48cdc9c9070086a6103605000000');
         $staticFrame = "\x01" . pack('N', strlen($staticGzip)) . $staticGzip;
         $noZlibUnpack = null;
         try {
            Wire::unpack($staticFrame, encoding: Wire::ENCODING_GZIP);
         }
         catch (Status $Status) {
            $noZlibUnpack = $Status->Code;
         }

         yield assert(
            assertion: $noZlibPack === Codes::Unimplemented
               && $noZlibUnpack === Codes::Unimplemented,
            description: 'Without ext-zlib, gzip pack/unpack fail cleanly with Status(Unimplemented)'
         );

         return;
      }

      // Real gzip pack/unpack/extract round-trip
      $plain = str_repeat('Bootgly gRPC payload! ', 200);
      $gzFrame = Wire::pack($plain, compressed: true, encoding: Wire::ENCODING_GZIP);
      $gzBuf = $gzFrame;
      $gzExtracted = Wire::extract($gzBuf, encoding: Wire::ENCODING_GZIP);

      // Tiny maxSize exceeded by gzip framing overhead on pack
      $gzPackTiny = null;
      try {
         Wire::pack('hi', compressed: true, maxSize: 10, encoding: Wire::ENCODING_GZIP);
      }
      catch (Status $Status) {
         $gzPackTiny = $Status->Code;
      }

      yield assert(
         assertion: $gzFrame[0] === "\x01"
            && strlen($gzFrame) < strlen($plain)
            && Wire::unpack($gzFrame, encoding: Wire::ENCODING_GZIP) === $plain
            && $gzExtracted === $plain
            && $gzBuf === ''
            && $gzPackTiny === Codes::ResourceExhausted,
         description: 'Wire gzip pack/unpack/extract round-trip and enforce maxSize on compressed outbound size'
      );

      // Concatenated multi-member gzip (2 and exact 16 members pass; 17 members > limit rejected)
      $twoMembers = (string) gzencode('part-one-') . (string) gzencode('part-two');
      $twoFrame = "\x01" . pack('N', strlen($twoMembers)) . $twoMembers;
      $sixteenMembers = str_repeat((string) gzencode('x'), 16);
      $sixteenFrame = "\x01" . pack('N', strlen($sixteenMembers)) . $sixteenMembers;
      $seventeenMembers = str_repeat((string) gzencode('x'), 17);
      $seventeenFrame = "\x01" . pack('N', strlen($seventeenMembers)) . $seventeenMembers;
      $tooManyMembers = null;
      try {
         Wire::unpack($seventeenFrame, encoding: Wire::ENCODING_GZIP);
      }
      catch (Status $Status) {
         $tooManyMembers = $Status->Code;
      }

      yield assert(
         assertion: Wire::unpack($twoFrame, encoding: Wire::ENCODING_GZIP) === 'part-one-part-two'
            && Wire::unpack($sixteenFrame, encoding: Wire::ENCODING_GZIP) === str_repeat('x', 16)
            && $tooManyMembers === Codes::Internal,
         description: 'Wire supports RFC 1952 multi-member gzip up to exact 16 members and rejects 17+'
      );

      // Corrupt, truncated and trailing-garbage gzip without leaking E_WARNING
      $validGz = (string) gzencode('valid payload');
      $badGzipBodies = [
         'not-gzip-at-all-1234567890',
         substr($validGz, 0, -4),          // truncated trailer
         $validGz . 'JUNK',                // trailing garbage
      ];
      $warnings = 0;
      set_error_handler(static function () use (&$warnings): bool {
         $warnings++;
         return true;
      });
      $badGzOk = true;
      try {
         foreach ($badGzipBodies as $badGz) {
            $badFrame = "\x01" . pack('N', strlen($badGz)) . $badGz;
            try {
               Wire::unpack($badFrame, encoding: Wire::ENCODING_GZIP);
               $badGzOk = false;
               break;
            }
            catch (Status $Status) {
               if ($Status->Code !== Codes::Internal) {
                  $badGzOk = false;
                  break;
               }
            }
         }
      }
      finally {
         restore_error_handler();
      }
      yield assert(
         assertion: $badGzOk === true && $warnings === 0,
         description: 'Wire rejects corrupt, truncated and trailing-garbage gzip with Internal and zero warnings'
      );

      // Real ~50 KiB -> 50 MiB gzip bomb aborted cleanly at maxSize without allocating 50 MiB
      $zeros = str_repeat("\x00", 50 * 1024 * 1024);
      $bombGz = (string) gzencode($zeros, 9);
      unset($zeros);
      $bombFrame = "\x01" . pack('N', strlen($bombGz)) . $bombGz;
      unset($bombGz);

      $memBefore = memory_get_usage(false);
      $bombUnpackCode = null;
      try {
         Wire::unpack($bombFrame, maxSize: 262_144, encoding: Wire::ENCODING_GZIP);
      }
      catch (Status $Status) {
         $bombUnpackCode = $Status->Code;
      }
      $memAfterUnpack = memory_get_usage(false);

      $bombBuf = $bombFrame;
      $bombExtractCode = null;
      try {
         Wire::extract($bombBuf, maxSize: 262_144, encoding: Wire::ENCODING_GZIP);
      }
      catch (Status $Status) {
         $bombExtractCode = $Status->Code;
      }

      // Also verify default 4 MiB cap rejects the 50 MiB bomb
      $bombDefaultCode = null;
      try {
         Wire::unpack($bombFrame, encoding: Wire::ENCODING_GZIP);
      }
      catch (Status $Status) {
         $bombDefaultCode = $Status->Code;
      }
      $memDelta = ($memAfterUnpack - $memBefore);

      yield assert(
         assertion: strlen($bombFrame) < 100_000
            && $bombUnpackCode === Codes::ResourceExhausted
            && $bombExtractCode === Codes::ResourceExhausted
            && $bombDefaultCode === Codes::ResourceExhausted
            && $bombBuf === ''
            && $memDelta < 4_194_304,
         description: 'Real 50 MiB gzip bomb aborts with ResourceExhausted and bounded RAM on unpack() and extract()'
      );

      // Zero-output RFC 1952 FNAME overhead flood rejected with Status(Internal)
      $fnameFlood = "\x1F\x8B\x08\x08\x00\x00\x00\x00\x00\x03"
         . str_repeat('a', 8192) . "\x00"
         . "\x03\x00"
         . "\x00\x00\x00\x00\x00\x00\x00\x00";
      $floodFrame = "\x01" . pack('N', strlen($fnameFlood)) . $fnameFlood;
      $floodCode = null;
      try {
         Wire::unpack($floodFrame, maxSize: 16_384, encoding: Wire::ENCODING_GZIP);
      }
      catch (Status $Status) {
         $floodCode = $Status->Code;
      }
      yield assert(
         assertion: $floodCode === Codes::Internal,
         description: 'Wire::inflate() rejects zero-output FNAME/header overhead floods with Status(Internal)'
      );

      // # L3 (D33): Wire::feed($chunk) carries #[SensitiveParameter]
      $feedChunkAttr = (new ReflectionParameter([Wire::class, 'feed'], 'chunk'))
         ->getAttributes(SensitiveParameter::class) !== [];
      yield assert(
         assertion: $feedChunkAttr === true,
         description: 'L3: Wire::feed($chunk) annotates $chunk with #[SensitiveParameter]'
      );
   }
);
