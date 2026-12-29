<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\MCP_Client;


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
      '1.1-mcp-client-legacy',
      '1.2-mcp-client-stateless',
      '1.3-mcp-client-versions',
      '1.4-mcp-client-probe',
      '1.5-mcp-client-results',
      '1.6-mcp-client-paging',
      '1.7-mcp-client-http',
      '1.8-mcp-client-headers',
      '1.9-mcp-client-cancel',
      '1.10-mcp-client-guards',
      '1.11-mcp-client-pins',
      '1.12-mcp-client-retry-after',
   ]
);
