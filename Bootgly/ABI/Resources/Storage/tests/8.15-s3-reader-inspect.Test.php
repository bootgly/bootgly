<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Resources\Storage;


use function array_keys;
use function assert;
use function var_export;

use Bootgly\ABI\Resources\Storage\Drivers\S3\Failure;
use Bootgly\ABI\Resources\Storage\Drivers\S3\Failure\Kinds;
use Bootgly\ABI\Resources\Storage\Drivers\S3\Reader;
use Bootgly\ACI\Tests\Suite\Test;


/**
 * The `HeadObject` reader the S3 driver and the S3 response resource share, offline: the size,
 * modification time, type, ETag and metadata of an answer, the length every S3 read trusts
 * (`weigh()`), and what a missing or malformed header reads.
 */
return new Test(
   description: 'Storage(S3) offline: Reader::inspect() reads the size, time, type, ETag and metadata of a HeadObject answer',
   test: function () {
      $subject = 'S3 HEAD /bucket/key';

      // # A full answer, as an HTTP client gives it (lowercase names, a header sent twice as a list)
      $inspected = Reader::inspect([
         'content-length' => '11',
         'last-modified' => 'Wed, 02 Dec 2026 10:00:00 GMT',
         'content-type' => 'text/plain; charset=utf-8',
         'etag' => '"5eb63bbbe01eeed093cb22bb8f5acdc3"',
         'x-amz-meta-owner' => 'rodrigo',
         'x-amz-meta-pages' => ['2', '3'],
         'accept-ranges' => 'bytes',
      ], $subject);
      yield assert(
         assertion: $inspected === [
            'size' => 11,
            'modified' => 1796205600,
            'type' => 'text/plain; charset=utf-8',
            'etag' => '"5eb63bbbe01eeed093cb22bb8f5acdc3"',
            'meta' => ['owner' => 'rodrigo', 'pages' => '2'],
         ],
         description: 'Every field is read; the ETag stays quoted, the metadata loses its prefix, a repeated header gives its first value, found: ' . var_export($inspected, true)
      );

      // # Names in another letter case; one header named twice: the first value counts
      $inspected = Reader::inspect([
         'Content-Length' => '3',
         'ETag' => '"first"',
         'etag' => '"second"',
         'Content-Type' => 'image/png',
         'X-Amz-Meta-Origin' => 'upload',
         'x-amz-meta-origin' => 'copy',
      ], $subject);
      yield assert(
         assertion: $inspected instanceof Failure === false
            && $inspected['size'] === 3
            && $inspected['etag'] === '"first"'
            && $inspected['type'] === 'image/png'
            && $inspected['meta'] === ['origin' => 'upload'],
         description: 'Header names match in any letter case, and a header named twice gives its first value, found: ' . var_export($inspected, true)
      );

      // # Missing optional headers read empty; a metadata name of digits is an integer key
      $inspected = Reader::inspect([
         'content-length' => '0',
         'x-amz-meta-' => 'nameless',
         'x-amz-meta-0' => 'a',
         'etag' => [],
      ], $subject);
      yield assert(
         assertion: $inspected instanceof Failure === false
            && $inspected['size'] === 0 && $inspected['modified'] === 0
            && $inspected['type'] === '' && $inspected['etag'] === ''
            && $inspected['meta'] === [0 => 'a'] && array_keys($inspected['meta']) === [0],
         description: 'A missing date, type or ETag reads empty, a nameless metadata header is skipped, a name of digits is an integer key, found: ' . var_export($inspected, true)
      );

      // # The size is never guessed: no length, or one that is not a length, is a Protocol failure
      $Failures = [
         'none' => Reader::inspect(['etag' => '"x"'], $subject),
         'negative' => Reader::inspect(['content-length' => '-5'], $subject),
         'lettered' => Reader::inspect(['content-length' => '12abc'], $subject),
         'twice' => Reader::inspect(['content-length' => ['5', '6']], $subject),
      ];
      $found = [];
      foreach ($Failures as $case => $Failure) {
         $found[$case] = $Failure instanceof Failure ? [$Failure->status, $Failure->kind, $Failure->message] : $Failure;
      }
      yield assert(
         assertion: $found === [
            'none' => [200, Kinds::Protocol, "{$subject}: no Content-Length"],
            'negative' => [200, Kinds::Protocol, "{$subject}: malformed Content-Length"],
            'lettered' => [200, Kinds::Protocol, "{$subject}: malformed Content-Length"],
            'twice' => [200, Kinds::Protocol, "{$subject}: malformed Content-Length"],
         ],
         description: 'No Content-Length, a negative, a lettered or two different ones are Protocol failures, found: ' . var_export($found, true)
      );

      // # weigh(): the length every S3 read trusts
      $weighed = [
         Reader::weigh([], 'S3 GET'),
         Reader::weigh(['content-length' => ' 42 '], 'S3 GET'),
         Reader::weigh(['content-length' => ['7', '7']], 'S3 GET'),
         Reader::weigh(['content-length' => '1234567890123456789'], 'S3 GET', 206),
         Reader::weigh(['content-length' => '3, 3'], 'S3 GET'),
         Reader::weigh(['content-length' => '3, 5'], 'S3 GET'),
         Reader::weigh(['content-length' => '3,'], 'S3 GET'),
      ];
      yield assert(
         assertion: $weighed[0] === null && $weighed[1] === 42 && $weighed[2] === 7
            && $weighed[3] instanceof Failure && $weighed[3]->status === 206
            && $weighed[4] === 3
            && $weighed[5] instanceof Failure && $weighed[6] instanceof Failure,
         description: 'weigh() is null without a length, reads a padded, repeated or merged equal one, and refuses more than 18 digits, two different values or an empty element'
      );

      // # Last-Modified: the three HTTP date forms, and nothing else
      $dates = [];
      foreach ([
         'Sun, 06 Nov 1994 08:49:37 GMT',
         'Sunday, 06-Nov-94 08:49:37 GMT',
         'Sun Nov  6 08:49:37 1994',
         'tomorrow',
         '+1 week',
         'Sun, 32 Nov 1994 08:49:37 GMT',
         'Mon, 06 Nov 1994 08:49:37 GMT',
         'Sun, 06 Nov 1994 08:49:37 +0300',
      ] as $date) {
         $Inspected = Reader::inspect(['content-length' => '1', 'last-modified' => $date], $subject);
         $dates[] = $Inspected instanceof Failure ? null : $Inspected['modified'];
      }
      yield assert(
         assertion: $dates === [784111777, 784111777, 784111777, 0, 0, 0, 0, 0],
         description: 'IMF-fixdate, RFC 850 and asctime read the same time; a relative date, an overflow, a wrong weekday or another zone reads 0, found: ' . var_export($dates, true)
      );
   }
);
