<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Observability\Collectors\Process;
use Bootgly\ACI\Observability\Collectors\Runtime;
use Bootgly\ACI\Tests\Suite\Test;


/**
 * An application collector extends a framework one and chains to its
 * constructor: `Runtime` and `Process` both keep a public constructor, even
 * when it has nothing to capture.
 */
return new Test(
   description: 'A subclass of a framework collector chains to the parent constructor',
   test: function () {
      // @ Runtime: a tenant-labelled subclass that chains up
      try {
         $Tenant = new class ('acme') extends Runtime {
            // * Config
            public string $tenant;


            public function __construct (string $tenant)
            {
               parent::__construct();

               // * Config
               $this->tenant = $tenant;
            }
         };
         $built = $Tenant->tenant === 'acme'
            && isSet($Tenant->collect()['runtime_included_files']);
      }
      catch (Throwable $Throwable) {
         $class = $Throwable::class;
         $built = "{$class}: {$Throwable->getMessage()}";
      }
      $shown = var_export($built, true);

      yield assert(
         assertion: $built === true,
         description: "a Runtime subclass chains to parent::__construct() and collects (got {$shown})"
      );

      // @ Process: the same contract on the sibling collector
      try {
         $Worker = new class ('w1') extends Process {
            // * Config
            public string $worker;


            public function __construct (string $worker)
            {
               parent::__construct();

               // * Config
               $this->worker = $worker;
            }
         };
         $built = $Worker->worker === 'w1'
            && isSet($Worker->collect()['process_uptime_seconds']);
      }
      catch (Throwable $Throwable) {
         $class = $Throwable::class;
         $built = "{$class}: {$Throwable->getMessage()}";
      }
      $shown = var_export($built, true);

      yield assert(
         assertion: $built === true,
         description: "a Process subclass chains to parent::__construct() and collects (got {$shown})"
      );
   }
);
