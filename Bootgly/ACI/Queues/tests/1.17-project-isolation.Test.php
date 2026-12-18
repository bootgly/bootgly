<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Queues;


use const BOOTGLY_STORAGE_DIR;
use function rtrim;
use Generator;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Context;
use Bootgly\ACI\Queues;
use Bootgly\ACI\Queues\Config;
use Bootgly\ACI\Queues\Job;
use Bootgly\ACI\Queues\tests\Recorder;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;


require_once __DIR__ . '/Recorder.php';


return new Test(
   description: 'Queues(Config): File path and Redis prefix isolate automatically per mounted project context while preserving explicit overrides',
   test: new Assertions(Case: function (): Generator {
      $previousProject = Context::$project;
      $storageRoot = rtrim(BOOTGLY_STORAGE_DIR, '/');
      $projectA = 'QueueIsoA';
      $projectB = 'QueueIsoB';

      try {
         // # 1. Unmounted defaults stay kit-global (BC)
         Context::reset();
         $Unmounted = new Config();

         // # 2. Mounted Project A vs Project B get isolated paths and prefixes
         Context::bind($projectA);
         $ConfigA = new Config();
         $ExplicitA = new Config(['prefix' => 'shared:', 'path' => '/custom/queues']);
         $ExplicitEmptyPrefixA = new Config(['prefix' => '']);

         Context::bind($projectB);
         $ConfigB = new Config();

         yield new Assertion(description: 'Config resolves isolated default File path and Redis prefix per mounted project while honoring explicit overrides')
            ->expect([
               'unmountedPath' => $Unmounted->path,
               'unmountedPrefix' => $Unmounted->prefix,
               'pathA' => $ConfigA->path,
               'prefixA' => $ConfigA->prefix,
               'pathB' => $ConfigB->path,
               'prefixB' => $ConfigB->prefix,
               'explicitPrefix' => $ExplicitA->prefix,
               'explicitPath' => $ExplicitA->path,
               'explicitEmptyPrefix' => $ExplicitEmptyPrefixA->prefix,
            ], Op::Identical, [
               'unmountedPath' => "{$storageRoot}/queues",
               'unmountedPrefix' => '',
               'pathA' => "{$storageRoot}/projects/{$projectA}/queues",
               'prefixA' => "{$projectA}:",
               'pathB' => "{$storageRoot}/projects/{$projectB}/queues",
               'prefixB' => "{$projectB}:",
               'explicitPrefix' => 'shared:',
               'explicitPath' => '/custom/queues',
               'explicitEmptyPrefix' => '',
            ])
            ->assert();

         // # 3. End-to-end two-project File queue isolation on the same queue name (`default`)
         $Clock = new Clock(1_700_000_000);

         Context::bind($projectA);
         $QueueA = (new Queues(['clock' => $Clock]))->fetch('default');
         $QueueA->clear();
         $JobA = new Job(Recorder::class, ['project' => 'A']);
         $QueueA->enqueue($JobA);

         Context::bind($projectB);
         $QueueB = (new Queues(['clock' => $Clock]))->fetch('default');
         $QueueB->clear();

         $countBWhileAQueued = $QueueB->count();
         $reserveBWhileAQueued = $QueueB->reserve();

         $JobB = new Job(Recorder::class, ['project' => 'B']);
         $QueueB->enqueue($JobB);

         $ClaimedA = $QueueA->reserve();
         $ClaimedB = $QueueB->reserve();
         $QueueA->clear();
         $QueueB->clear();

         yield new Assertion(description: 'Two projects sharing the default queue name on File driver never see or consume each other\'s jobs')
            ->expect([
               'countBWhileAQueued' => $countBWhileAQueued,
               'reserveBWhileAQueued' => $reserveBWhileAQueued,
               'claimedA' => $ClaimedA instanceof Job && $ClaimedA->id === $JobA->id && $ClaimedA->payload === ['project' => 'A'],
               'claimedB' => $ClaimedB instanceof Job && $ClaimedB->id === $JobB->id && $ClaimedB->payload === ['project' => 'B'],
               'aDrained' => $QueueA->reserve() === null,
               'bDrained' => $QueueB->reserve() === null,
            ], Op::Identical, [
               'countBWhileAQueued' => 0,
               'reserveBWhileAQueued' => null,
               'claimedA' => true,
               'claimedB' => true,
               'aDrained' => true,
               'bDrained' => true,
            ])
            ->assert();
      }
      finally {
         Context::bind($previousProject);
         remove_recursively("{$storageRoot}/projects/{$projectA}");
         remove_recursively("{$storageRoot}/projects/{$projectB}");
      }
   }),
);
