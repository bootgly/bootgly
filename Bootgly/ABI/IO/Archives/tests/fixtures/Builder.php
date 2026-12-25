<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\IO\Archives\tests\fixtures;


use function array_key_exists;
use function bin2hex;
use function crc32;
use function file_put_contents;
use function gzdeflate;
use function pack;
use function random_bytes;
use function str_repeat;
use function strlen;


/**
 * Minimal PKZIP binary fixture writer for `Bootgly\ABI\IO\Archives\Zip` tests.
 *
 * Supports both valid archives and deliberate protocol/security anomalies
 * (custom methods, flags, modes, ZIP64 fields, data descriptors, EOCD comments,
 * overlapping offsets, and local/central mismatches).
 */
final class Builder
{
   /**
    * Build a PKZIP archive in memory and write it under `$directory`.
    *
    * @param string $directory Existing temporary directory.
    * @param array<int,array<string,mixed>> $entries Entry specifications.
    * @param array<string,mixed> $eocd Optional EOCD overrides (`comment`, `disk`, `start`, `here`, `total`, `size`, `offset`, `zip64Locator`).
    */
   public static function write (string $directory, array $entries, array $eocd = []): string
   {
      $file = "{$directory}/" . bin2hex(random_bytes(8)) . '.zip';
      file_put_contents($file, self::build($entries, $eocd));

      return $file;
   }

   /**
    * Build a PKZIP archive byte string.
    *
    * @param array<int,array<string,mixed>> $entries
    * @param array<string,mixed> $eocd
    */
   public static function build (array $entries, array $eocd = []): string
   {
      $body = '';
      $directory = '';
      $count = 0;

      foreach ($entries as $spec) {
         $path = (string) ($spec['path'] ?? '');
         $localName = array_key_exists('localName', $spec) ? (string) $spec['localName'] : $path;
         $data = (string) ($spec['data'] ?? '');
         $method = (int) ($spec['method'] ?? 8);
         $localMethod = array_key_exists('localMethod', $spec) ? (int) $spec['localMethod'] : $method;

         if (array_key_exists('packed', $spec)) {
            $packed = (string) $spec['packed'];
         }
         else if ($method === 8) {
            $deflated = gzdeflate($data, 9);
            $packed = $deflated === false ? '' : $deflated;
         }
         else {
            $packed = $data;
         }

         $crc = array_key_exists('crc', $spec) ? (int) $spec['crc'] : (crc32($data) & 0xFFFFFFFF);
         $compressed = array_key_exists('compressed', $spec) ? (int) $spec['compressed'] : strlen($packed);
         $size = array_key_exists('size', $spec) ? (int) $spec['size'] : strlen($data);

         $descriptorMode = $spec['dataDescriptor'] ?? null;
         if (array_key_exists('flags', $spec)) {
            $flags = (int) $spec['flags'];
         }
         else {
            $flags = 0;
            if (($spec['encrypted'] ?? false) === true) {
               $flags |= 0x0001;
            }
            if ($descriptorMode !== null) {
               $flags |= 0x0008;
            }
         }
         $localFlags = array_key_exists('localFlags', $spec) ? (int) $spec['localFlags'] : $flags;

         $centralExtra = (string) ($spec['centralExtra'] ?? '');
         $localExtra = (string) ($spec['localExtra'] ?? '');
         if (($spec['zip64'] ?? false) === true) {
            $centralExtra .= pack('vvPP', 0x0001, 16, $size, $compressed);
         }

         $creator = (int) ($spec['creator'] ?? 3);
         $made = ($creator << 8) | 20;
         $external = array_key_exists('mode', $spec) ? (((int) $spec['mode']) << 16) : (int) ($spec['external'] ?? 0);
         $disk = (int) ($spec['disk'] ?? 0);

         $offset = array_key_exists('offset', $spec) ? (int) $spec['offset'] : strlen($body);
         $emitLocal = ($spec['emitLocal'] ?? true) === true;

         if ($emitLocal) {
            $lCrc = array_key_exists('localCrc', $spec)
               ? (int) $spec['localCrc']
               : ($descriptorMode !== null ? 0 : $crc);
            $lComp = array_key_exists('localCompressed', $spec)
               ? (int) $spec['localCompressed']
               : ($descriptorMode !== null ? 0 : $compressed);
            $lSize = array_key_exists('localSize', $spec)
               ? (int) $spec['localSize']
               : ($descriptorMode !== null ? 0 : $size);

            $body .= pack(
               'VvvvvvVVVvv',
               0x04034b50,
               20,
               $localFlags,
               $localMethod,
               0,
               0,
               $lCrc,
               $lComp,
               $lSize,
               strlen($localName),
               strlen($localExtra)
            );
            $body .= $localName . $localExtra . $packed;

            if ($descriptorMode === '16') {
               $ddCrc = (int) ($spec['ddCrc'] ?? $crc);
               $ddComp = (int) ($spec['ddCompressed'] ?? $compressed);
               $ddSize = (int) ($spec['ddSize'] ?? $size);
               $body .= pack('VVVV', 0x08074b50, $ddCrc, $ddComp, $ddSize);
            }
            else if ($descriptorMode === '12') {
               $ddCrc = (int) ($spec['ddCrc'] ?? $crc);
               $ddComp = (int) ($spec['ddCompressed'] ?? $compressed);
               $ddSize = (int) ($spec['ddSize'] ?? $size);
               $body .= pack('VVV', $ddCrc, $ddComp, $ddSize);
            }
         }

         $comment = (string) ($spec['comment'] ?? '');
         $directory .= pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50,
            $made,
            20,
            $flags,
            $method,
            0,
            0,
            $crc,
            $compressed,
            $size,
            strlen($path),
            strlen($centralExtra),
            strlen($comment),
            $disk,
            0,
            $external,
            $offset
         );
         $directory .= $path . $centralExtra . $comment;
         $count++;
      }

      if (array_key_exists('cdTrailing', $eocd)) {
         $directory .= (string) $eocd['cdTrailing'];
      }

      $cdOffset = array_key_exists('offset', $eocd) ? (int) $eocd['offset'] : strlen($body);
      $cdSize = array_key_exists('size', $eocd) ? (int) $eocd['size'] : strlen($directory);
      $disk = (int) ($eocd['disk'] ?? 0);
      $start = (int) ($eocd['start'] ?? 0);
      $here = array_key_exists('here', $eocd) ? (int) $eocd['here'] : $count;
      $total = array_key_exists('total', $eocd) ? (int) $eocd['total'] : $count;
      $archiveComment = (string) ($eocd['comment'] ?? '');

      $zip64Locator = ($eocd['zip64Locator'] ?? false) === true
         ? "PK\x06\x07" . str_repeat("\0", 16)
         : '';

      $end = pack(
         'VvvvvVVv',
         0x06054b50,
         $disk,
         $start,
         $here,
         $total,
         $cdSize,
         $cdOffset,
         strlen($archiveComment)
      ) . $archiveComment;

      return $body . $directory . $zip64Locator . $end;
   }
}
