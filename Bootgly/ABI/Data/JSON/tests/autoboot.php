<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\JSON\Tests;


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
      '1.1-canonical-rfc8785-values',
      '1.2-canonical-utf16-key-sorting',
      '1.3-canonical-guards-and-errors',
      '2.1-merge-rfc7396-apply',
      '2.2-merge-rfc7396-diff',
      '2.3-merge-guards-and-errors',
      '3.1-json-facade',
   ]
);
