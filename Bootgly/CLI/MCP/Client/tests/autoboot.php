<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\CLI\MCP\Client;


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
      '1.1-mcp-stdio-client-eras',
      '1.2-mcp-stdio-client-probe',
      '1.3-mcp-stdio-client-pipes',
      '1.4-mcp-stdio-client-timeout',
      '1.5-mcp-stdio-client-lifecycle',
      '1.6-mcp-stdio-client-tight',
      '1.7-mcp-stdio-client-start-trace',
      '1.8-mcp-stdio-client-refusals',
      '1.9-mcp-stdio-client-horizon',
      '1.10-mcp-stdio-client-pins',
   ]
);
