<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Context;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Validators\MIME;


return new Test(
   description: 'MIME validator confines uploads to the active mounted project\'s Context::upload() directory',
   test: new Assertions(Case: function (): Generator {
      $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
      $suffix = bin2hex(random_bytes(3));
      $slugA = "MimeProjA~{$suffix}";
      $slugB = "MimeProjB~{$suffix}";
      $PNG = (string) base64_decode(
         'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
      );

      $purge = static function (string $path) use (&$purge): void {
         if (is_link($path)) {
            @unlink($path);
            return;
         }
         if (is_dir($path)) {
            foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
               $purge("{$path}/{$entry}");
            }
            @rmdir($path);
            return;
         }
         @unlink($path);
      };

      $dirA = "{$storage}/projects/{$slugA}/temp/files/downloaded";
      $dirB = "{$storage}/projects/{$slugB}/temp/files/downloaded";
      $fileA = "{$dirA}/upload-{$suffix}.png";
      $fileB = "{$dirB}/upload-{$suffix}.png";
      $fileKit = BOOTGLY_UPLOADS_DIR . "upload-{$suffix}.png";

      try {
         @mkdir($dirA, 0700, true);
         @mkdir($dirB, 0700, true);
         @mkdir(BOOTGLY_UPLOADS_DIR, 0700, true);
         file_put_contents($fileA, $PNG);
         file_put_contents($fileB, $PNG);
         file_put_contents($fileKit, $PNG);

         $Rule = new MIME('image/png');
         $record = static fn (string $path): array => [
            'name' => 'img.png',
            'size' => 67,
            'type' => 'image/png',
            'error' => 0,
            'tmp_name' => $path,
         ];

         Context::bind($slugA);
         yield new Assertion(description: 'Project A accepts a PNG inside Project A\'s upload dir')
            ->expect($Rule->validate('avatar', $record($fileA), []))
            ->to->be(true)
            ->assert();

         yield new Assertion(description: 'Project A rejects a PNG inside Project B\'s upload dir')
            ->expect($Rule->validate('avatar', $record($fileB), []))
            ->to->be(false)
            ->assert();

         yield new Assertion(description: 'Project A rejects a PNG in legacy kit-level BOOTGLY_UPLOADS_DIR')
            ->expect($Rule->validate('avatar', $record($fileKit), []))
            ->to->be(false)
            ->assert();

         Context::reset();
         yield new Assertion(description: 'Unmounted process still accepts a PNG in BOOTGLY_UPLOADS_DIR')
            ->expect($Rule->validate('avatar', $record($fileKit), []))
            ->to->be(true)
            ->assert();
      }
      finally {
         Context::reset();
         @unlink($fileKit);
         $purge("{$storage}/projects/{$slugA}");
         $purge("{$storage}/projects/{$slugB}");
      }
   })
);
