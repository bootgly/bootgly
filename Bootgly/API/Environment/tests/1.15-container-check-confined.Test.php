<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Environment;


use const BOOTGLY_ROOT_BASE;
use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use function assert;
use function fclose;
use function file_put_contents;
use function getenv;
use function is_resource;
use function proc_close;
use function proc_open;
use function rmdir;
use function stream_get_contents;
use function trim;
use function unlink;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'Container::check() under an open_basedir that hides a marker: absent, never a crash; a visible one still counts',
   test: function () {
      // ! A marker of our own inside the allowed paths; `/.dockerenv` stays outside them
      $dir = Temporaries::reserve('container-confined');
      $marker = "{$dir}/dockerenv";
      file_put_contents($marker, '');
      $Environment = getenv();
      unset($Environment['BOOTGLY_DOCKER'], $Environment['BOOTGLY_STORAGE_DIR']);

      try {
         // @ A child confined to the repository and the marker's directory
         $Process = proc_open(
            [
               PHP_BINARY,
               '-d', 'open_basedir=' . BOOTGLY_ROOT_BASE . ":{$dir}",
               '-r', 'require $_SERVER["argv"][1]; $C = \Bootgly\API\Environment\Container::class; echo var_export($C::check([$_SERVER["argv"][2]]), true), " ", var_export($C::check(["/.dockerenv"]), true);',
               BOOTGLY_ROOT_DIR . 'autoboot.php',
               $marker,
            ],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $Pipes,
            BOOTGLY_ROOT_BASE,
            $Environment
         );
         assert(is_resource($Process));
         fclose($Pipes[0]);
         $output = (string) stream_get_contents($Pipes[1]);
         $error = (string) stream_get_contents($Pipes[2]);
         fclose($Pipes[1]);
         fclose($Pipes[2]);
         proc_close($Process);

         yield assert(
            assertion: trim($output) === 'true false',
            description: "a visible marker counts, a hidden one is absent: {$output}{$error}"
         );
      }
      finally {
         @unlink($marker);
         @rmdir($dir);
      }
   }
);
