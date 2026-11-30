<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


namespace Bootgly\CLI\MCP;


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
      '1.1-mcp-stdio-process',
      '1.2-mcp-stdio-framing',
      '1.3-mcp-stdio-bounds',
      '1.4-mcp-stdio-construction',
      '1.5-mcp-stdio-leaks',
      '1.6-mcp-stdio-loggers',
      '1.7-mcp-stdio-stateless',
      '1.8-mcp-stdio-skills',
      // # 1.4.0: no JSON-RPC batches on 2025-06-18+ sessions
      '1.9-mcp-stdio-batches',
   ]
);
