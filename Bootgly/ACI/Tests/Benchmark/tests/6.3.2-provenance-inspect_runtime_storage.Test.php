<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Benchmark\Provenance;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


$version = [];
$available = 0;
exec('git --version 2>/dev/null', $version, $available);

/**
 * What the framework writes under its storage while it runs never changes the
 * source identity of the checkout it runs from.
 *
 * A benchmark sweep confirms that identity at every round boundary and rejects
 * the round when it moved. A server writing its metrics snapshots into
 * `storage/observability/` beside a sweep — a suite doing so beside another in a
 * parallel run — made every boundary capture after it differ: the snapshots
 * were not ignored, so they counted as untracked source. So did the dot-less
 * markers specs leave at the storage root, until the whole storage was ignored.
 */
return new Test(
   description: 'It should keep the source identity of a checkout while the framework writes its runtime storage',
   skip: $available !== 0 || is_file(BOOTGLY_ROOT_DIR . '.gitignore') === false,
   test: new Assertions(Case: function (): Generator
   {
      // ! A checkout carrying the framework's own ignore rules
      $directory = Temporaries::reserve('provenance-runtime-storage');
      $root = escapeshellarg($directory);
      copy(BOOTGLY_ROOT_DIR . '.gitignore', "{$directory}/.gitignore");
      file_put_contents("{$directory}/tracked.txt", "tracked\n");
      exec("git -C {$root} init --quiet");
      exec("git -C {$root} add .gitignore tracked.txt");
      exec(
         "git -C {$root} -c user.name=Bootgly -c user.email=tests@bootgly.local "
         . '-c commit.gpgsign=false commit --quiet -m initial'
      );

      // @ The identity before and while a server keeps its runtime state there
      $before = Provenance::inspect('framework', $directory, ascend: false);
      $files = [
         // # The metrics endpoint's snapshots (`<storage>/observability/<instance>/`)
         'storage/observability/HTTP_Server_CLI.8080/worker-1001.json',
         'storage/observability/HTTP_Server_CLI.8080/.0123456789abcdef.tmp',
         'storage/observability/HTTP_Server_CLI.8080/retired.json',
         'storage/observability/Demo~HTTP_Server_CLI.8080.away/worker-1002.json',
         // # Process state and logs
         'storage/pids/HTTP_Server_CLI.8080.json',
         'storage/pids/HTTP_Server_CLI.8080.lock',
         'storage/logs/server.log',
         // # Dot-less markers at the storage root: a file and a directory's file
         'storage/tcp-revive-backoff-8080',
         'storage/console-arm-1001-123456789/armed',
      ];
      foreach ($files as $file) {
         @mkdir(dirname("{$directory}/{$file}"), 0o700, true);
         file_put_contents("{$directory}/{$file}", '{}');
      }
      $during = Provenance::inspect('framework', $directory, ascend: false);
      $untracked = (string) shell_exec("git -C {$root} ls-files --others --exclude-standard");

      remove_recursively($directory);

      yield new Assertion(
         description: 'Runtime storage is never source: the identity stays clean and unchanged',
         fallback: "Runtime storage counted as source: {$untracked}"
      )
         ->expect([
            'dirty before' => $before['framework-dirty'],
            'dirty during' => $during['framework-dirty'],
            'unchanged' => $during === $before,
         ], Op::Identical, [
            'dirty before' => 'false',
            'dirty during' => 'false',
            'unchanged' => true,
         ])
         ->assert();
   })
);
