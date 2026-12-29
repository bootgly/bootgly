<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Context\Tests;


use const BOOTGLY_ROOT_BASE;
use const PHP_BINARY;
use function assert;
use function chmod;
use function chown;
use function fclose;
use function file_put_contents;
use function function_exists;
use function getenv;
use function is_array;
use function is_dir;
use function is_resource;
use function json_decode;
use function mkdir;
use function posix_geteuid;
use function proc_close;
use function proc_open;
use function realpath;
use function str_contains;
use function stream_get_contents;
use function symlink;
use function trim;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Context;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'Context: honors explicit env BOOTGLY_STORAGE_DIR for mounted projects and keeps loosened folders in refusal chains',
   test: function () {
      $base = (string) realpath(Temporaries::reserve('context-env-and-chain'));
      $kit = "{$base}/kit";
      $storage = "{$base}/estado";
      $probe = "{$base}/probe.php";

      mkdir("{$kit}/projects/App", 0755, true);
      mkdir($storage, 0700, true);
      // ! Simulate a project living under a group-writable (0775) parent
      chmod("{$kit}/projects", 0775);

      file_put_contents($probe, <<<'PHP'
<?php
$root = $argv[1];
$localStorage = $argv[2];
$predefine = $argv[3] ?? '';
if ($predefine !== '') {
   define('BOOTGLY_STORAGE_BASE', rtrim($predefine, '/'));
   define('BOOTGLY_STORAGE_DIR', rtrim($predefine, '/') . '/');
}
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($root, '/') . '/autoboot.php';

use Bootgly\ABI\Context;

Context::bind('App', $localStorage);
$prepared = Context::prepare();
echo json_encode([
   'root' => Context::$root,
   'prepared' => $prepared,
   'reason' => Context::$reason,
   'locate' => Context::locate(),
   'sessions' => Context::locate('sessions'),
   'locks' => Context::locate('locks/seeders/App.lock'),
   'queues' => Context::locate('queues'),
   'schedule' => Context::locate('schedule'),
   'upload' => Context::upload(),
]);
PHP);

      $run = static function (array $env, string $predefine = '') use ($probe, $kit): array {
         $childEnv = getenv();
         unset($childEnv['BOOTGLY_STORAGE_DIR']);
         foreach ($env as $key => $value) {
            $childEnv[$key] = $value;
         }

         $pipes = [];
         $Process = proc_open(
            [PHP_BINARY, $probe, BOOTGLY_ROOT_BASE, "{$kit}/projects/App/storage/", $predefine],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $kit,
            $childEnv
         );
         if (is_resource($Process) === false) {
            return ['code' => -1, 'data' => null, 'raw' => ''];
         }
         $stdout = (string) stream_get_contents($pipes[1]);
         fclose($pipes[1]);
         fclose($pipes[2]);
         $code = proc_close($Process);
         $decoded = json_decode(trim($stdout), true);

         return [
            'code' => $code,
            'data' => is_array($decoded) ? $decoded : null,
            'raw' => $stdout,
         ];
      };

      $project = Context::$project;
      $root = Context::$root;

      try {
         // # Control: without env BOOTGLY_STORAGE_DIR, the 0775 project parent is refused
         $withoutEnv = $run([]);
         $dataWithout = $withoutEnv['data'];
         yield assert(
            assertion: $withoutEnv['code'] === 0
               && is_array($dataWithout)
               && ($dataWithout['root'] ?? null) === "{$kit}/projects/App/storage/"
               && ($dataWithout['prepared'] ?? null) === false
               && str_contains((string) ($dataWithout['reason'] ?? ''), "{$kit}/projects")
               && is_dir("{$kit}/projects/App/storage") === false,
            description: 'Without env BOOTGLY_STORAGE_DIR, mounted project keeps local storage and refuses 0775 ancestor: ' . $withoutEnv['raw']
         );

         // # Fix: explicit env BOOTGLY_STORAGE_DIR moves mounted project storage to <BOOTGLY_STORAGE_DIR>/projects/<slug>/
         $withEnv = $run(['BOOTGLY_STORAGE_DIR' => $storage]);
         $dataWith = $withEnv['data'];
         $expectedRoot = "{$storage}/projects/App/";
         yield assert(
            assertion: $withEnv['code'] === 0
               && is_array($dataWith)
               && ($dataWith['root'] ?? null) === ''
               && ($dataWith['prepared'] ?? null) === true
               && ($dataWith['reason'] ?? null) === ''
               && ($dataWith['locate'] ?? null) === $expectedRoot
               && ($dataWith['sessions'] ?? null) === "{$expectedRoot}sessions"
               && ($dataWith['locks'] ?? null) === "{$expectedRoot}locks/seeders/App.lock"
               && ($dataWith['queues'] ?? null) === "{$expectedRoot}queues"
               && ($dataWith['schedule'] ?? null) === "{$expectedRoot}schedule"
               && ($dataWith['upload'] ?? null) === "{$expectedRoot}temp/files/downloaded/"
               && is_dir("{$storage}/projects/App") === true
               && is_dir("{$kit}/projects/App/storage") === false,
            description: 'Explicit env BOOTGLY_STORAGE_DIR relocates mounted project storage and prepares cleanly: ' . $withEnv['raw']
         );

         // # Safety check stays intact on the chosen BOOTGLY_STORAGE_DIR root
         chmod("{$storage}/projects/App", 0775);
         $unsafeChosen = $run(['BOOTGLY_STORAGE_DIR' => $storage]);
         $dataUnsafe = $unsafeChosen['data'];
         chmod("{$storage}/projects/App", 0700);
         yield assert(
            assertion: $unsafeChosen['code'] === 0
               && is_array($dataUnsafe)
               && ($dataUnsafe['prepared'] ?? null) === false
               && str_contains((string) ($dataUnsafe['reason'] ?? ''), "{$storage}/projects/App"),
            description: 'Explicit env BOOTGLY_STORAGE_DIR still refuses unsafe 0775 permissions under the chosen root: ' . $unsafeChosen['raw']
         );

         // # Pre-defined constant wins over a different env BOOTGLY_STORAGE_DIR (stays project-local)
         $otherStorage = "{$base}/predefined";
         mkdir($otherStorage, 0700, true);
         $mismatched = $run(['BOOTGLY_STORAGE_DIR' => $storage], $otherStorage);
         $dataMismatch = $mismatched['data'];
         yield assert(
            assertion: $mismatched['code'] === 0
               && is_array($dataMismatch)
               && ($dataMismatch['root'] ?? null) === "{$kit}/projects/App/storage/"
               && ($dataMismatch['prepared'] ?? null) === false,
            description: 'Mismatched env BOOTGLY_STORAGE_DIR does not override a pre-defined storage constant: ' . $mismatched['raw']
         );

         // # Refusal chain keeps previously collected loosened folders when a later ancestor is a symlink
         $chainReal = "{$base}/chain-real";
         $chainLink = "{$base}/chain-link";
         mkdir("{$chainReal}/projects/App/storage", 0755, true);
         symlink($chainReal, $chainLink);
         chmod("{$chainReal}/projects", 0775);
         chmod("{$chainReal}/projects/App", 0775);
         Context::bind('App', "{$chainLink}/projects/App/storage/");
         $refused = Context::prepare(create: false);
         $chainReason = Context::$reason;
         yield assert(
            assertion: $refused === false
               && str_contains($chainReason, "{$chainLink}/projects/App")
               && str_contains($chainReason, "{$chainLink}/projects")
               && str_contains($chainReason, "{$chainLink} is a symbolic link"),
            description: "Refusal chain preserves loosened folders discovered before hitting a symlink ancestor: {$chainReason}"
         );

         // # BOOT-13 (Item 33) root-only leg: foreign-owned ancestor preserves loosened 0775 folders below it
         if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $foreign = "{$base}/foreign-owner";
            mkdir("{$foreign}/kit/projects/App/storage", 0755, true);
            chmod("{$foreign}/kit/projects", 0775);
            chmod("{$foreign}/kit", 0775);
            chown($foreign, 65533);
            Context::bind('App', "{$foreign}/kit/projects/App/storage/");
            $foreignRefused = Context::prepare(create: false);
            $foreignReason = Context::$reason;
            yield assert(
               assertion: $foreignRefused === false
                  && str_contains($foreignReason, "{$foreign}/kit/projects")
                  && str_contains($foreignReason, "{$foreign}/kit")
                  && str_contains($foreignReason, "{$foreign} is owned by uid 65533"),
               description: "Context::ensure() reports foreign owner AND every 0775 folder in one reason: {$foreignReason}"
            );
         }
      }
      finally {
         Context::bind($project, $root);
         @chmod("{$kit}/projects", 0755);
         @chmod("{$storage}/projects/App", 0700);
         @chmod("{$base}/foreign-owner/kit/projects", 0755);
         @chmod("{$base}/foreign-owner/kit", 0755);
         remove_recursively($base);
      }
   }
);
