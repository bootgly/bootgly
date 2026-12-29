<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\MCP\tests;


use const BOOTGLY_ROOT_DIR;
use const BOOTGLY_WORKING_DIR;
use function crc32;
use function define;
use function defined;
use function function_exists;
use function posix_geteuid;

use Bootgly\ABI\Context;
use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Suite;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Segments;


/**
 * MCP over Streamable HTTP (`Router\MCP`) against a live test-mode server
 * with TWO workers: a session opened on one worker must be resumed on the
 * other (the session store crosses workers). Each spec builds its own
 * transport with its own store prefix, in a shared-memory segment of the
 * specs' own (removed at teardown).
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

      HTTP_Server_CLI::pretest($Suite, 'MCP', __DIR__);

      $HTTP_Server_CLI = new HTTP_Server_CLI(Mode: Modes::Test);
      $HTTP_Server_CLI->configure(new HTTP_Server_CLI\Configs(
         host: '0.0.0.0',
         // ? 8105 — 8081-8097 belong to the other E2E suites, 8098 to
         //   ACME_Challenge (and the E2E upstream fixture), 8099 to ACME_Swap,
         //   8100 to ACME_E2E, 8101 to E2E_DualStack, 8102 is the E2E TLS
         //   upstream fixture, 8103 is E2E_Idle and 8104 is E2E_Deferred.
         port: 8105,
         workers: 2,
         health: '/health'
      ));

      $HTTP_Server_CLI->start();

      $HTTP_Server_CLI->Commands->command('test');

      // @ Teardown: terminate workers and release state lock so the next
      //   suite running in the same master PHP process can bind/lock cleanly.
      $HTTP_Server_CLI->Process->stopping = true;
      $HTTP_Server_CLI->Process->Children->terminate();
      $HTTP_Server_CLI->Process->State->clean();

      // @ The specs' session stores, the sweep stamps of the specs that fill
      //   (or refuse) their stores and the stamp segment one spec makes refuse:
      //   shared-memory segments removed so no run leaves state behind
      //   (never the project's own stores or stamps)
      $scope = Context::identify();
      if ($scope === '') {
         $scope = BOOTGLY_WORKING_DIR;
      }
      $EUID = function_exists('posix_geteuid') === true ? (string) posix_geteuid() : '';
      $Segments = [
         Segments::derive() => 16_777_216,
         Segments::derive(Segments::CAPACITY) => 32_768,
         Segments::derive(Segments::STREAMS) => 32_768,
         Segments::derive(Segments::REFUSAL) => 8_192,
      ];
      $filled = [
         [Segments::derive(Segments::CAPACITY), 'mcp-spec-1.11:'],
         [Segments::derive(Segments::STREAMS), 'mcp-spec-1.12:'],
         [Segments::derive(), 'mcp-spec-1.29-refuse:'],
      ];
      foreach ($filled as [$segment, $prefix]) {
         $stampSegment = crc32("bootgly.mcp.sweeps\0{$scope}\0{$EUID}\0shared\0{$segment}\0{$prefix}") & 0x7fffffff;
         $Segments[$stampSegment > 0 ? $stampSegment : 1] = 65_536;
      }
      foreach ($Segments as $segment => $size) {
         $Store = new Cache(['driver' => 'shared', 'segment' => $segment, 'size' => $size]);
         // ! Attach (a cheap read) — destroy() removes an attached segment only
         $Store->check('teardown');
         $Driver = $Store->Driver;
         if ($Driver instanceof Shared) {
            $Driver->destroy();
         }
      }

      return true;
   },
   suiteName: __NAMESPACE__,
   // * Data
   tests: [
      '1.1-flow_across_workers',
      '1.2-session_rules',
      '1.3-session_expiry',
      '1.4-accept_matrix',
      '1.5-body_limit',
      '1.6-origin_validation',
      '1.7-get_stream',
      '1.8-methods',
      '1.9-delete',
      '1.10-construction',
      '1.11-store_capacity',
      '1.12-stream_slots',
      // Authentication that may defer: the unchanged Authentication
      //   middleware inside a route middleware's deferral, and the nested
      //   handoff from the handler
      '1.13-deferred_authentication',
      '1.14-nested_handoff',
      // The deferring mode of Authentication in front of the transport,
      //   which runs inline inside it; the identity shapes a session binds to
      '1.15-authentication_mode_in_front',
      '1.16-identity_shapes',
      // The sessionless path of the stateless revision (core switch on)
      '1.17-sessionless_flow',
      '1.18-sessionless_headers',
      '1.19-sessionless_status',
      '1.20-sessionless_sessions',
      '1.21-sessionless_cancellation',
      // Protocol extensions (Skills, Tasks) on the sessionless path
      '1.22-sessionless_extensions',
      // The route's bounds: a tool-call budget of its own (`timeout`, a nested
      //   handoff inside a running deferral) and live sessions per principal
      '1.23-bounds_construction',
      '1.24-timeout_plain',
      '1.25-timeout_authentication',
      '1.26-sessions_bound',
      '1.27-sessions_pruning',
      '1.28-sessions_renewal',
      '1.29-sessions_race',
      // # 1.4.0: the sessions bound on a Redis store (REDIS_HOST)
      '1.30-sessions_redis',
      // # 1.4.0: an int identity and its digits are two principals
      '1.31-identity_types',
      // # 1.4.0: no JSON-RPC batches on 2025-06-18+ sessions
      '1.32-batches_by_revision',
      // # 1.4.0: a tool past timeout is answered -32001 and logged
      '1.33-timeout_answer',
      // # 1.4.0: the timeout re-arms for every message of a batch
      '1.34-timeout_batch',
      // # 1.4.0: a TTL above Cache::HORIZON minus the index margin is refused at construction
      '1.35-ttl_horizon',
      // # 1.4.0: the sessionless strip keeps the cookies a guard parsed (charged once)
      '1.36-sessionless_cookie_charge',
      // # 1.4.0: a user row (an array or an object) binds a session by its id
      '1.37-identity_rows',
      // # 1.5.0: project and EUID isolation for default MCP session/stamp stores
      '1.38-project_isolation',
      // # 1.6.0: Eviction stops a JSON-RPC/MCP batch without running later calls or calling Reporter
      '1.39-eviction_batch',
   ]
);
