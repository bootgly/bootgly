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
            $badTemplate = str_contains($Exception->getMessage(), 'Unsupported migration template: unknown');
         }

         yield assert(
            assertion: $badTemplate === true,
            description: 'Migrations::create() refuses unknown templates'
         );

         // # 3. Built-in templates (`queues`, `sessions`) compile cleanly on PostgreSQL, MySQL and SQLite and carry no framework license
         $genDir = "{$dir}/generated";
         $DB = new SQL(['driver' => 'sqlite', 'database' => "{$dir}/app.sqlite"]);
         $Runner = new Runner($DB, $genDir, "{$dir}/migrations.lock");
         $queuesFile = $Runner->create('create_bootgly_jobs_table', 'queues');
         $sessionsFile = $Runner->create('create_bootgly_sessions_table', 'sessions');

         $queuesCode = (string) file_get_contents($queuesFile);
         $sessionsCode = (string) file_get_contents($sessionsFile);
         $noLicense = str_contains($queuesCode, 'Licensed under MIT') === false
            && str_contains($sessionsCode, 'Licensed under MIT') === false;

         $QueuesMig = $Runner->Migrations->load($queuesFile);
         $SessionsMig = $Runner->Migrations->load($sessionsFile);

         $compiledAll = true;
         foreach (['pgsql', 'mysql', 'sqlite'] as $driver) {
            $Schema = (new SQL(['driver' => $driver]))->structure();
            $qUp = $QueuesMig->up($Schema);
            $qDown = $QueuesMig->down($Schema);
            $sUp = $SessionsMig->up($Schema);
            $sDown = $SessionsMig->down($Schema);

            if (
               $qUp === null || $qDown === null || $sUp === null || $sDown === null
               || str_contains($qUp->SQL, 'bootgly_jobs') === false
               || str_contains($sUp->SQL, 'bootgly_sessions') === false
            ) {
               $compiledAll = false;
            }
         }

         yield assert(
            assertion: is_file($queuesFile)
               && is_file($sessionsFile)
               && str_contains(basename($queuesFile), '_create_bootgly_jobs_table.php')
               && str_contains(basename($sessionsFile), '_create_bootgly_sessions_table.php')
               && $noLicense === true
               && $compiledAll === true,
            description: 'Generated queues and sessions migrations carry no framework license and compile on PostgreSQL, MySQL and SQLite'
         );

         // # 4. Both generated migrations run up() and down(2) cleanly on live SQLite
         $applied = $Runner->up();
         $StatusUp = $Runner->report();

         // Verify both tables accept rows immediately after up()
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

         $reverted = $Runner->down(2);
         $StatusDown = $Runner->report();

         yield assert(
            assertion: count($applied) === 2
               && count($StatusUp['applied']) === 2
               && $Op1->error === null
               && $Op2->error === null
               && count($reverted) === 2
               && $StatusDown['applied'] === [],
            description: 'Both generated queues and sessions migrations run up and down cleanly on SQLite'
         );
      }
      finally {
         remove_recursively($dir);
      }
   }
);
