<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\MCP;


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
      '1.1-mcp-initialize',
      '1.2-mcp-negotiate',
      '1.3-mcp-lifecycle',
      '1.4-mcp-tools',
      '1.5-mcp-resources',
      '1.6-mcp-prompts',
      '1.7-mcp-stateless',
      '1.8-mcp-dispatcher',
      '1.9-mcp-flow',
      '1.10-mcp-context',
      '1.11-mcp-fibers',
      '1.12-mcp-batch-screen',
      '1.13-mcp-stateless-switch',
      '1.14-mcp-stateless-meta',
      '1.15-mcp-stateless-results',
      '1.16-mcp-stateless-batch',
      '1.17-mcp-stateless-metadata',
      '1.18-mcp-stateless-headers',
      '1.19-mcp-extensions',
      '1.20-mcp-extension-resources',
      '1.21-mcp-skills',
      '1.22-mcp-skills-frontmatter',
      '1.23-mcp-skills-files',
      '1.24-mcp-tasks',
      '1.25-mcp-skills-scoping',
      '1.26-mcp-skills-bounds',
      '1.27-mcp-skills-confinement',
      '1.28-mcp-skills-memory',
      '1.29-mcp-skills-anchored-walk',
      '1.30-mcp-skills-working-directory',
      '1.31-mcp-skills-thread-safe',
   ]
);
