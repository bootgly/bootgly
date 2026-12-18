<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Context;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;


return new Test(
   description: 'AutoTLS defaults its storage and challenge paths to the mounted project subtree',
   test: function () {
      $storage = rtrim(BOOTGLY_STORAGE_DIR, '/') . '/';

      try {
         // # Unmounted: preserves kit-level security/tls/
         Context::reset();
         $Unmounted = new AutoTLS(
            domains: ['example.com'],
            email: 'ops@example.com'
         );
         yield assert(
            assertion: $Unmounted->path === "{$storage}security/tls/"
               && $Unmounted->challenges === "{$storage}security/tls/challenges/",
            description: "unmounted AutoTLS keeps kit-level security/tls/ ({$Unmounted->path})"
         );

         // # Mounted projects get isolated security/tls/ subtrees
         Context::bind('TlsApp~One');
         $ProjectA = new AutoTLS(
            domains: ['one.example.com'],
            email: 'ops@example.com'
         );

         Context::bind('TlsApp~Two');
         $ProjectB = new AutoTLS(
            domains: ['two.example.com'],
            email: 'ops@example.com'
         );

         yield assert(
            assertion: $ProjectA->path === "{$storage}projects/TlsApp~One/security/tls/"
               && $ProjectA->challenges === "{$storage}projects/TlsApp~One/security/tls/challenges/"
               && $ProjectB->path === "{$storage}projects/TlsApp~Two/security/tls/"
               && $ProjectB->challenges === "{$storage}projects/TlsApp~Two/security/tls/challenges/",
            description: "mounted projects receive isolated AutoTLS paths ({$ProjectA->path} vs {$ProjectB->path})"
         );

         // # Explicit path override still wins while mounted
         $Explicit = new AutoTLS(
            domains: ['custom.example.com'],
            email: 'ops@example.com',
            path: '/tmp/bootgly-custom-tls',
            challenges: '/tmp/bootgly-shared-challenges'
         );
         yield assert(
            assertion: $Explicit->path === '/tmp/bootgly-custom-tls/'
               && $Explicit->challenges === '/tmp/bootgly-shared-challenges/',
            description: 'explicit path and challenges overrides remain respected while mounted'
         );
      }
      finally {
         Context::reset();
      }
   }
);
