<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Schema\Tests\MigrationGenerator;


use function assert;
use function basename;
use function count;
use function date;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function is_file;
use function mkdir;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function symlink;
use function time;
use InvalidArgumentException;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Schema\Migrations;
use Bootgly\ADI\Databases\SQL\Schema\Runner;


return new Test(
   description: 'SCH-22 & Phase 9b generator: Migrations::create() refuses same-second collisions, generates portable queues/sessions migrations with no license block, and runs up/down cleanly',
   test: function () {
      $dir = Temporaries::reserve('schema-migration-generator');

      try {
         // # 1. SCH-22: same-second colliding slug refuses overwrite, preserves edited content,
         //      keeps '0' slug intact, and refuses dangling symlinks via atomic sibling temp + link()
         $Migrations = new Migrations("{$dir}/collide");
         $first = $Migrations->create('Add users');
         $edited = (string) file_get_contents($first) . "\n// edited by user\n";
         file_put_contents($first, $edited);

         $collided = false;
         try {
            $Migrations->create('add-users!');
         }
         catch (InvalidArgumentException $Exception) {
            $collided = str_contains($Exception->getMessage(), 'Migration already exists:');
         }

         $zeroFile = $Migrations->create('0');

         $symDir = "{$dir}/sym-check";
         mkdir($symDir, 0700, true);
         $outside = "{$dir}/outside_target.php";
         $SymMigrations = new Migrations($symDir);
         $danglingRefused = false;
         $ts = date('YmdHis');
         $nextTs = date('YmdHis', time() + 1);
         symlink($outside, "{$symDir}/{$ts}_dangle.php");
         symlink($outside, "{$symDir}/{$nextTs}_dangle.php");
         try {
            $SymMigrations->create('dangle');
         }
         catch (InvalidArgumentException $Exception) {
            $danglingRefused = str_contains($Exception->getMessage(), 'Migration already exists:');
         }

         yield assert(
            assertion: $collided === true
               && file_get_contents($first) === $edited
               && is_file($zeroFile)
               && str_ends_with(basename($zeroFile), '_0.php')
               && $danglingRefused === true
               && file_exists($outside) === false,
            description: 'Migrations::create() refuses same-second collisions and dangling symlinks atomically while preserving the "0" slug (SCH-22)'
         );

         // # 2. Unknown template throws InvalidArgumentException without creating any file
         $badTemplate = false;
         try {
            $Migrations->create('create_foo', 'unknown');
         }
         catch (InvalidArgumentException $Exception) {
            $badTemplate = str_contains($Exception->getMessage(), 'Unsupported migration template: unknown')
               && str_contains($Exception->getMessage(), 'Expected one of: cache, queues, sessions.');
         }

         yield assert(
            assertion: $badTemplate === true,
            description: 'Migrations::create() refuses unknown templates'
         );

         // # 3. Built-in templates (`cache`, `queues`, `sessions`) compile cleanly on PostgreSQL, MySQL and SQLite and carry no framework license
         $genDir = "{$dir}/generated";
         $DB = new SQL(['driver' => 'sqlite', 'database' => "{$dir}/app.sqlite"]);
         $Runner = new Runner($DB, $genDir, "{$dir}/migrations.lock");
         $cacheFile = $Runner->create('create_bootgly_cache_table', 'cache');
         $queuesFile = $Runner->create('create_bootgly_jobs_table', 'queues');
         $sessionsFile = $Runner->create('create_bootgly_sessions_table', 'sessions');

         $cacheCode = (string) file_get_contents($cacheFile);
         $queuesCode = (string) file_get_contents($queuesFile);
         $sessionsCode = (string) file_get_contents($sessionsFile);
         $noLicense = str_contains($cacheCode, 'Licensed under MIT') === false
            && str_contains($queuesCode, 'Licensed under MIT') === false
            && str_contains($sessionsCode, 'Licensed under MIT') === false;

         $CacheMig = $Runner->Migrations->load($cacheFile);
         $QueuesMig = $Runner->Migrations->load($queuesFile);
         $SessionsMig = $Runner->Migrations->load($sessionsFile);

         $compiledAll = true;
         foreach (['pgsql', 'mysql', 'sqlite'] as $driver) {
            $Schema = (new SQL(['driver' => $driver]))->structure();
            $cUp = $CacheMig->up($Schema);
            $cDown = $CacheMig->down($Schema);
            $qUp = $QueuesMig->up($Schema);
            $qDown = $QueuesMig->down($Schema);
            $sUp = $SessionsMig->up($Schema);
            $sDown = $SessionsMig->down($Schema);

            if (
               $cUp === null || $cDown === null || $qUp === null || $qDown === null || $sUp === null || $sDown === null
               || str_contains($cUp->SQL, 'bootgly_cache') === false
               || str_contains($qUp->SQL, 'bootgly_jobs') === false
               || str_contains($sUp->SQL, 'bootgly_sessions') === false
            ) {
               $compiledAll = false;
            }
         }

         yield assert(
            assertion: is_file($cacheFile)
               && is_file($queuesFile)
               && is_file($sessionsFile)
               && str_contains(basename($cacheFile), '_create_bootgly_cache_table.php')
               && str_contains(basename($queuesFile), '_create_bootgly_jobs_table.php')
               && str_contains(basename($sessionsFile), '_create_bootgly_sessions_table.php')
               && $noLicense === true
               && $compiledAll === true,
            description: 'Generated cache, queues and sessions migrations carry no framework license and compile on PostgreSQL, MySQL and SQLite'
         );

         // # 4. All three generated migrations run up() and down(3) cleanly on live SQLite
         $applied = $Runner->up();
         $StatusUp = $Runner->report();

         // Verify all three tables accept rows immediately after up()
         $Op0 = $DB->query(
            'INSERT INTO "bootgly_cache" ("key_hash", "prefix", "payload", "tags", "expires_at", "updated_at") VALUES (?, ?, ?, ?, ?, ?)',
            [str_repeat('c', 64), 'app:', 'eA==', '', 1_700_003_600, 1_700_000_000]
         );
         $DB->Pool->wait($Op0);
         $Op1 = $DB->query(
            'INSERT INTO "bootgly_jobs" ("queue", "status", "payload", "attempts", "available_at", "created_at") VALUES (?, ?, ?, ?, ?, ?)',
            ['default', 'ready', 'eA==', 0, 1_700_000_000, 1_700_000_000]
         );
         $DB->Pool->wait($Op1);
         $Op2 = $DB->query(
            'INSERT INTO "bootgly_sessions" ("id", "revision", "payload", "expires_at", "updated_at") VALUES (?, ?, ?, ?, ?)',
            [str_repeat('a', 64), 'rev1', 'eA==', 1_700_003_600, 1_700_000_000]
         );
         $DB->Pool->wait($Op2);

         $reverted = $Runner->down(3);
         $StatusDown = $Runner->report();

         yield assert(
            assertion: count($applied) === 3
               && count($StatusUp['applied']) === 3
               && $Op0->error === null
               && $Op1->error === null
               && $Op2->error === null
               && count($reverted) === 3
               && $StatusDown['applied'] === [],
            description: 'All three generated cache, queues and sessions migrations run up and down cleanly on SQLite'
         );
      }
      finally {
         remove_recursively($dir);
      }
   }
);
