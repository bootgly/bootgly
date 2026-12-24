<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use function Bootgly\ABI\copy_recursively;
use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Context;
use Bootgly\ABI\Resources\Cache;
use Bootgly\ACI\Observability;
use Bootgly\ACI\Observability\Exporters\JSON;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Databases\SQL\Lock;
use Bootgly\API\Projects;


return new Test(
   description: 'Under umask 0002 a project and its storage are created writable by their owner only',
   test: function () {
      $base = Temporaries::reserve('umask');
      $permissions = static function (string $path): int {
         clearstatcache();

         return (int) @fileperms($path) & 0777;
      };
      // ! Folders another identity may write to, by path
      $sweep = static function (string $folder): array {
         clearstatcache();
         $loose = [];
         $Entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
         );
         foreach ($Entries as $Entry) {
            if ($Entry->isDir() && ($Entry->getPerms() & 0022) !== 0) {
               $loose[] = $Entry->getPathname();
            }
         }

         return $loose;
      };

      $project = Context::$project;
      $root = Context::$root;
      $mask = umask(0002);
      try {
         // @ `projects create`, and `projects import` of what git checked out under the same umask
         $created = Projects::generate(
            BOOTGLY_ROOT_DIR . 'Bootgly/commands/stubs/WPI', 'App', ['interfaces' => ['WPI']], "{$base}/"
         );
         $loose = $sweep($base);
         yield assert(
            assertion: $created === true && is_dir("{$base}/App/router") && $loose === [],
            description: 'the folders of a created project: ' . json_encode($loose)
         );
         mkdir("{$base}/clone");
         mkdir("{$base}/clone/router");
         copy("{$base}/App/App.Project.php", "{$base}/clone/App.Project.php");
         $imported = Projects::import("{$base}/clone", 'Group/Other', ['interfaces' => ['WPI']], "{$base}/");
         $source = $permissions("{$base}/clone");
         remove_recursively("{$base}/clone");
         $loose = $sweep($base);
         yield assert(
            assertion: $imported === true && $source === 0775 && is_dir("{$base}/Group/Other/router") && $loose === [],
            description: 'the folders of an imported project: ' . json_encode($loose)
         );

         // @ The first `migrate`: the lock creates `storage/`, which nobody else may
         //   write to — the folders of the locks are left to the accounts of the group
         Context::bind('App', "{$base}/App/storage/");
         $Lock = new Lock("{$base}/App/storage/locks/migrations/default.lock");
         $held = $Lock->acquire();
         $Lock->release();
         $loose = $sweep($base);
         yield assert(
            assertion: $held === true
               && $loose === ["{$base}/App/storage/locks", "{$base}/App/storage/locks/migrations"],
            description: 'the storage the first migration creates: ' . json_encode($loose)
         );
         remove_recursively("{$base}/App/storage");

         // @ A metrics snapshot, in `storage/` itself or below it
         Context::bind('Two', "{$base}/Two/storage/");
         $Observability = new Observability(collectors: false);
         $dumped = $Observability->dump(new JSON, "{$base}/Two/storage/metrics.json")
            && $Observability->dump(new JSON, "{$base}/Two/storage/metrics/worker.json");
         $loose = $sweep($base);
         yield assert(
            assertion: $dumped === true && $loose === ["{$base}/Two/storage/metrics"],
            description: 'the storage a metrics snapshot creates: ' . json_encode($loose)
         );

         // @ A file cache: its own folder may be shared with the group, never
         //   the `storage/` above it
         $Cache = new Cache(['driver' => 'file', 'path' => "{$base}/One/storage/cache"]);
         $stored = $Cache->store('key', 'value');
         yield assert(
            assertion: $stored === true
               && $permissions("{$base}/One/storage") === 0755
               && $permissions("{$base}/One/storage/cache") === 0775,
            description: 'the storage a cache creates'
         );

         // @ The kit's own storage, created by a log line, a benchmark run, an
         //   artifact, a stored microbenchmark, a test snapshot or the metrics of a
         //   mounted project
         //   — in a process of its own: its place is a constant
         $script = 'define("BOOTGLY_STORAGE_DIR", $argv[2]); require $argv[1]; umask(0002);'
            . ' match ($argv[3]) {'
            . '    "log" => new Bootgly\ACI\Logs\Handlers\File(BOOTGLY_STORAGE_DIR . "logs/{channel}.log")'
            . '       ->handle(new Bootgly\ACI\Logs\Data\Record(Bootgly\ACI\Logs\Data\Levels::Notice, "app", "line")),'
            . '    "benchmark" => Bootgly\ACI\Tests\Benchmark\Artifacts::create("case"),'
            . '    "artifact" => Bootgly\ACI\Tests\Benchmark\Artifacts::commit(BOOTGLY_STORAGE_DIR . "reports/one.json", "{}"),'
            . '    "results" => Bootgly\ACI\Tests\Benchmark\Microbenchmark\Results::save('
            . '       BOOTGLY_STORAGE_DIR . "micro", ["case" => "one", "runtime" => ["php" => "8"]]'
            . '    ),'
            . '    "snapshot" => new Bootgly\ACI\Tests\Assertion\Snapshots\FileStorageSnapshot()->capture("one", 1),'
            . '    "metrics" => Bootgly\ABI\Context::bind("App", dirname(BOOTGLY_STORAGE_DIR) . "/App/storage/")'
            . '       ?? new Bootgly\ACI\Observability(collectors: false)->dump('
            . '          new Bootgly\ACI\Observability\Exporters\JSON, BOOTGLY_STORAGE_DIR . "metrics.json"'
            . '       ),'
            . ' };';
         $writers = [
            'log' => 'logs/app.log',
            'benchmark' => 'tests/benchmarks/case/runs',
            'artifact' => 'reports/one.json',
            'results' => 'micro/one.php-8.json',
            'snapshot' => 'tests/snapshots/one.snap',
            'metrics' => 'metrics.json'
         ];
         $modes = [];
         foreach ($writers as $writer => $entry) {
            shell_exec(
               escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 -r ' . escapeshellarg($script)
               . ' ' . escapeshellarg(BOOTGLY_ROOT_DIR . 'autoboot.php')
               . ' ' . escapeshellarg("{$base}/{$writer}/") . " {$writer} 2>&1"
            );
            clearstatcache();
            $modes[$writer] = file_exists("{$base}/{$writer}/{$entry}") ? decoct($permissions("{$base}/{$writer}")) : 'missing';
         }
         yield assert(
            assertion: $modes === array_fill_keys(array_keys($writers), '755'),
            description: 'the kit storage each of its writers creates: ' . json_encode($modes)
         );

         // @ A tighter umask is still honoured
         umask(0077);
         copy_recursively("{$base}/App", "{$base}/Private");
         yield assert(
            assertion: $permissions("{$base}/Private") === 0700,
            description: 'umask 0077 keeps a copied folder at 0700'
         );
      }
      finally {
         umask($mask);
         Context::bind($project, $root);
         remove_recursively($base);
      }
   }
);
