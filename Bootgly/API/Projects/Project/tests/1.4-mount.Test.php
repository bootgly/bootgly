<?php

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'Project::mount() prepares the environment without running the entry closure',
   test: function () {
      // ! mount() defines BOOTGLY_PROJECT once per process — exercised in a child
      $fixture = __DIR__ . '/fixtures/mount_probe.php';
      $environment = 'BOOTGLY_MOUNT_ROOT=' . escapeshellarg(BOOTGLY_ROOT_BASE);
      $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture) . ' 2>/dev/null';

      $output = (string) shell_exec("$environment $command");

      yield assert(
         assertion: str_contains($output, 'constant:yes;'),
         description: 'mount() defines BOOTGLY_PROJECT as this project — got: ' . trim($output)
      );

      yield assert(
         assertion: str_contains($output, 'provenance:Mount/Sample;'),
         description: 'mount() stamps the log provenance with the canonical folder id'
      );

      yield assert(
         assertion: str_contains($output, 'context:Mount~Sample;'),
         description: 'mount() stamps Bootgly\\ABI\\Context::$project with the encoded project slug'
      );

      yield assert(
         assertion: str_contains($output, 'entry-ran;') === false,
         description: 'the boot entry closure never runs on a mount'
      );

      yield assert(
         assertion: str_contains($output, 'reboot:refused;'),
         description: 'a boot() after mount() throws — one project per process'
      );

      // # Temp project dir verifies mount() binds "{$Project->path}storage/" ignoring BOOTGLY_STORAGE_DIR
      $lab = (string) realpath(Temporaries::reserve('project-mount-local'));
      $otherStorage = "{$lab}/other-storage/";
      $tempProjectDir = "{$lab}/TempProj";
      mkdir($tempProjectDir, 0o755, true);
      mkdir($otherStorage, 0o700, true);
      $tempProbe = "{$tempProjectDir}/probe.php";
      file_put_contents($tempProbe, <<<'PHP'
<?php
use Bootgly\ABI\Context;
use Bootgly\API\Projects\Project;

$root = getenv('BOOTGLY_MOUNT_ROOT');
if ($root === false) {
   exit(2);
}
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($root, '/') . '/autoboot.php';

$Project = new Project(
   boot: static function (): void {},
   exportable: false,
   name: 'Temp Proj',
   folder: 'Temp/Proj'
);
$Project->mount();

echo json_encode([
   'path' => $Project->path,
   'root' => Context::$root,
   'locate' => Context::locate('files'),
   'storageEnv' => BOOTGLY_STORAGE_DIR,
]);
PHP);
      try {
         $localOut = trim((string) shell_exec(
            'BOOTGLY_MOUNT_ROOT=' . escapeshellarg(BOOTGLY_ROOT_BASE)
            . ' BOOTGLY_STORAGE_DIR=' . escapeshellarg($otherStorage)
            . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tempProbe) . ' 2>/dev/null'
         ));
         $localData = json_decode($localOut, true);
         yield assert(
            assertion: is_array($localData)
               && ($localData['root'] ?? null) === "{$tempProjectDir}/storage/"
               && ($localData['locate'] ?? null) === "{$tempProjectDir}/storage/files"
               && ($localData['storageEnv'] ?? null) === $otherStorage,
            description: "mount() binds {\$Project->path}storage/ ignoring BOOTGLY_STORAGE_DIR (got: {$localOut})"
         );
      }
      finally {
         @unlink($tempProbe);
         @rmdir($tempProjectDir);
         @rmdir($otherStorage);
         @rmdir($lab);
      }
   }
);
