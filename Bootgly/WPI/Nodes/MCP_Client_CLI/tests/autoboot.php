<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\MCP_Client_CLI\tests;


use const BOOTGLY_ROOT_DIR;
use function define;
use function defined;

use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Suite;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Segments;


/**
 * The MCP HTTP client (`MCP_Client_CLI`) against a live test-mode server of
 * its own — Bootgly's MCP transport with the stateless switch off, on, and
 * behind the deferring `Authentication`, plus request handlers that call it
 * from `defer()` — and against the fake server (`server.php`, a child
 * process per case) for the wire bytes, the probe table, the recoveries,
 * the token and the event streams. One worker: a client kept across two
 * requests meets itself in the same process. The routes are the same in
 * every case (`routes.php`): the client never sends `X-Bootgly-Test`.
 */
return new Suite(
   // * Config
   autoBoot: function (Suite|null $Suite = null): true {
      Display::show(Display::NONE);

      // @ A project context is required for the process state lock.
      if ( ! defined('BOOTGLY_PROJECT') ) {
         // ! A copy: the suites of one process share it, and some cases write in it
         $projectFile = BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/fixtures/demo_project.php';
         $TestProject = require $projectFile;
         define('BOOTGLY_PROJECT', $TestProject);
      }

      HTTP_Server_CLI::pretest($Suite, 'MCP_Client', __DIR__);

      $HTTP_Server_CLI = new HTTP_Server_CLI(Mode: Modes::Test);
      $HTTP_Server_CLI->configure(new HTTP_Server_CLI\Configs(
         host: '0.0.0.0',
         // ? 8116 — dedicated port outside DNS_Client_CLI E2E (8106) and the
         //   other E2E suites (8081-8115) so suites can run in parallel
         port: 8116,
         workers: 1,
         health: '/health'
      ));

      $HTTP_Server_CLI->start();

      $HTTP_Server_CLI->Commands->command('test');

      // @ Teardown: terminate workers and release state lock so the next
      //   suite running in the same master PHP process can bind/lock cleanly.
      $HTTP_Server_CLI->Process->stopping = true;
      $HTTP_Server_CLI->Process->Children->terminate();
      $HTTP_Server_CLI->Process->State->clean();

      // @ The session stores of the routes: their segment removed
      $Store = new Cache(['driver' => 'shared', 'segment' => Segments::derive(Segments::CLIENT), 'size' => 1_048_576]);
      // ! Attach (a cheap read) — destroy() removes an attached segment only
      $Store->check('teardown');
      $Driver = $Store->Driver;
      if ($Driver instanceof Shared) {
         $Driver->destroy();
      }

      return true;
   },
   suiteName: __NAMESPACE__,
   // * Data
   tests: [
      '1.1-mcp-http-client-eras',
      '1.2-mcp-http-client-wire',
      '1.3-mcp-http-client-recovery',
      '1.4-mcp-http-client-token',
      '1.5-mcp-http-client-sse',
      '1.6-mcp-http-client-deferral',
      '1.7-mcp-http-client-oauth',
      '1.8-mcp-http-client-pins',
      '1.9-mcp-http-client-streaming',
      '1.10-mcp-http-client-resolution',
   ]
);
