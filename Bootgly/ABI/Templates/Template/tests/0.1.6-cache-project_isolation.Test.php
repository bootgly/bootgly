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
use Bootgly\ACI\Tests\Temporaries;


/**
 * `Template` inherits per-project compiled cache isolation from
 * `Cache\Config::locate()`, placing compiled PHP under
 * `storage/projects/<scope>/cache[-<euid>]/templates` while keeping the shared
 * `storage/projects` container traversable (`0755`).
 */
return new Test(
   description: 'Compiled templates isolate per mounted project under storage/projects/<scope>/cache/templates with 0755 storage/projects',
   test: function () {
      $lab = (string) realpath(Temporaries::reserve('template-project-isolation'));
      chmod($lab, 0o700);
      $storage = "{$lab}/kit/storage";
      $boot = "{$lab}/boot.php";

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

      try {
         mkdir($storage, 0o700, true);

         file_put_contents($boot, '<?php
[, $storage, $code] = $argv;
define(\'BOOTGLY_ROOT_BASE\', ' . var_export(BOOTGLY_ROOT_BASE, true) . ');
define(\'BOOTGLY_ROOT_DIR\', ' . var_export(BOOTGLY_ROOT_DIR, true) . ');
define(\'BOOTGLY_WORKING_BASE\', ' . var_export(BOOTGLY_WORKING_BASE, true) . ');
define(\'BOOTGLY_WORKING_DIR\', ' . var_export(BOOTGLY_WORKING_DIR, true) . ');
define(\'BOOTGLY_STORAGE_BASE\', rtrim($storage, \'/\'));
define(\'BOOTGLY_STORAGE_DIR\', $storage);
define(\'BOOTGLY_VERSION\', ' . var_export(BOOTGLY_VERSION, true) . ');
define(\'BOOTGLY_SAPI\', \'cli\');
spl_autoload_register(static function (string $class): void {
   $file = BOOTGLY_ROOT_DIR . str_replace(\'\\\\\', \'/\', $class) . \'.php\';
   if (is_file($file)) {
      require $file;
   }
});
require BOOTGLY_ROOT_DIR . \'Bootgly/ABI/autoboot.php\';
require $code;
');

         $slugA = 'TplA~' . bin2hex(random_bytes(3));
         $slugB = 'TplB~' . bin2hex(random_bytes(3));
         $raw = 'Hello @> $name; ' . bin2hex(random_bytes(4));
         $codeFile = "{$lab}/run.php";
         $errFile = "{$lab}/stderr.log";

         $code = '<?php
use Bootgly\ABI\Context;
use Bootgly\ABI\Resources\Cache\Config;
use Bootgly\ABI\Templates\Template;

$slugA = ' . var_export($slugA, true) . ';
$slugB = ' . var_export($slugB, true) . ';
$raw = ' . var_export($raw, true) . ';
$base = rtrim(BOOTGLY_STORAGE_DIR, \'/\');

try {
   Context::bind($slugA);
   $TemplateA = new Template($raw);
   $outputA = $TemplateA->render([\'name\' => \'Alpha\']);
   /** @var string $cacheA */
   $cacheA = (fn (): string => $this->cache)->call($TemplateA);

   clearstatcache(true);
   $projectsMode = is_dir("{$base}/projects") ? (fileperms("{$base}/projects") & 0o777) : null;

   Context::bind($slugB);
   $TemplateB = new Template($raw);
   $outputB = $TemplateB->render([\'name\' => \'Beta\']);
   /** @var string $cacheB */
   $cacheB = (fn (): string => $this->cache)->call($TemplateB);

   // @ Clearing Project B compiled template must leave Project A untouched
   @unlink($cacheB);

   echo json_encode([
      \'outputA\' => $outputA,
      \'outputB\' => $outputB,
      \'cacheA\' => $cacheA,
      \'cacheB\' => $cacheB,
      \'cacheAExists\' => is_file($cacheA),
      \'cacheBExists\' => is_file($cacheB),
      \'projectsMode\' => $projectsMode,
   ]);
}
finally {
   Context::bind($slugA);
   Config::forget();
   Context::bind($slugB);
   Config::forget();
   Context::reset();
}
';
         file_put_contents($codeFile, $code);

         $stdout = (string) shell_exec(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($boot)
            . ' ' . escapeshellarg("{$storage}/")
            . ' ' . escapeshellarg($codeFile)
            . ' 2>' . escapeshellarg($errFile)
         );
         $stderr = is_file($errFile) ? (string) file_get_contents($errFile) : '';
         $decoded = json_decode(trim($stdout), true);
         $data = is_array($decoded) ? $decoded : ['stdout' => $stdout];

         $outputA = is_string($data['outputA'] ?? null) ? $data['outputA'] : '';
         $outputB = is_string($data['outputB'] ?? null) ? $data['outputB'] : '';
         $cacheA = is_string($data['cacheA'] ?? null) ? $data['cacheA'] : '';
         $cacheB = is_string($data['cacheB'] ?? null) ? $data['cacheB'] : '';

         yield assert(
            assertion: $stderr === ''
               && str_starts_with($outputA, 'Hello Alpha')
               && str_starts_with($outputB, 'Hello Beta')
               && dirname($cacheA) === "{$storage}/projects/{$slugA}/cache/templates"
               && dirname($cacheB) === "{$storage}/projects/{$slugB}/cache/templates"
               && $cacheA !== $cacheB
               && ($data['cacheAExists'] ?? null) === true
               && ($data['cacheBExists'] ?? null) === false,
            description: 'identical template source compiles into distinct per-project cache directories in an isolated 0700 storage tree (' . var_export([$data, $stderr], true) . ')'
         );

         yield assert(
            assertion: ($data['projectsMode'] ?? null) === 0o755,
            description: 'storage/projects container is created with mode 0755 (got ' . (is_int($data['projectsMode'] ?? null) ? sprintf('0%o', $data['projectsMode']) : var_export($data['projectsMode'] ?? null, true)) . ')'
         );
      }
      finally {
         $purge($lab);
      }
   }
);
