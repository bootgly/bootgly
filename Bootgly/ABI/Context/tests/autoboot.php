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


use Bootgly\ACI\Tests\Suite;


return new Suite(
   // * Config
   autoBoot: __DIR__,
   autoInstance: true,
   autoReport: true,
   autoSummarize: true,
   exitOnFailure: true,
   // * Data
   suiteName: __NAMESPACE__,
   tests: [
      '1.1-context-contract',
      // # 1.5.8: a refusal names every loosened folder of the chain
      '1.2-refusal-chain',
      // # 1.5.8: folders a group shares, below a storage it cannot write to
      '1.3-share',
      // # 1.5.8: the commands a refusal names
      '1.4-remedy',
      // # 1.6.0: explicit env BOOTGLY_STORAGE_DIR for mounted projects and full refusal chains
      '1.5-env-storage-and-foreign-owner',
   ]
);
