<?php

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\E2E_Deferred;


use const BOOTGLY_ROOT_DIR;
use function define;
use function defined;
use function fake_skip;
use function wipe;

use Bootgly\ABI\Resources\Storage;
use Bootgly\ABI\Resources\Storage\tests\fixtures\S3 as Fake;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Suite;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\S3;


require_once BOOTGLY_ROOT_DIR . 'Bootgly/ABI/Resources/Storage/tests/disk.php';
require_once BOOTGLY_ROOT_DIR . 'Bootgly/ABI/Resources/Storage/tests/fixtures/S3.php';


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

      HTTP_Server_CLI::pretest($Suite, 'E2E_Deferred');

      // ! The local S3 fake behind the `S3` response resource (the cases script its delays
      //   through `$GLOBALS['BOOTGLY_E2E_DEFERRED_S3']`, inherited by the worker on fork)
      $base = null;
      $Fake = null;
      $Resources = [];
      if (fake_skip() === false) {
         $base = Temporaries::reserve('wpi-e2e-deferred-s3');
         $Fake = Fake::start($base);
         $GLOBALS['BOOTGLY_E2E_DEFERRED_S3'] = $Fake;
         $Resources['S3'] = S3::provide(
            new Storage(['default' => 'files', 'disks' => ['files' => ['driver' => 's3'] + $Fake->configure()]]),
            part: 5 * 1024 * 1024,
            budget: 10 * 1024 * 1024,
            concurrency: 2,
            timeout: 5,
            connectTimeout: 2
         );
      }

      $HTTP_Server_CLI = new HTTP_Server_CLI(Mode: Modes::Test);
      $HTTP_Server_CLI->configure(new HTTP_Server_CLI\Configs(
         host: '0.0.0.0',
         // ? 8104 — 8081-8097 belong to the other E2E suites, 8098 to
         //   ACME_Challenge (and the E2E upstream fixture), 8099 to ACME_Swap,
         //   8100 to ACME_E2E, 8101 to E2E_DualStack, 8102 is the E2E TLS
         //   upstream fixture and 8103 is E2E_Idle.
         port: 8104,
         workers: 1,
         health: '/health'
      ), new HTTP_Server_CLI\Response\Configs(Resources: $Resources));

      $HTTP_Server_CLI->start();

      $HTTP_Server_CLI->Commands->command('test');

      // @ Teardown: terminate workers and release state lock so the next
      //   suite running in the same master PHP process can bind/lock cleanly.
      $HTTP_Server_CLI->Process->stopping = true;
      $HTTP_Server_CLI->Process->Children->terminate();
      $HTTP_Server_CLI->Process->State->clean();

      $Fake?->stop();
      if ($base !== null) {
         wipe($base);
      }

      return true;
   },
   suiteName: __NAMESPACE__,
   // * Data
   tests: [
      '1.1-fields_and_params_survive_await',
      '1.2-outer_use_request_is_scrubbed',
      '1.3-session_write_after_await_persists',
      '1.4-session_first_touch_after_await_sets_cookie',
      '1.5-session_write_then_throw_persists_and_500',
      '1.6-credentials_and_files_survive_await',
      '1.7-pipelined_request_waits_for_parked',
      '1.8-session_write_then_sse_handoff_persists',
      '1.9-session_write_then_client_leaves_not_persisted',
      '1.10-session_write_around_nested_defer_persists',
      // BG-14: Throwables from deferred work reach the Recovering boundaries
      '2.1-boundary_answers_deferred_throw',
      '2.2-boundary_fresh_response_and_session',
      '2.3-nested_boundaries_innermost_first',
      '2.4-throwing_recover_replaces_throwable',
      '2.5-global_boundary_answers',
      '2.6-admission_not_rerun',
      '2.7-timeout_recovered_as_503',
      '2.8-route_snapshot_cleared_per_request',
      '2.9-boundary_handoff_single_wire',
      '2.10-chain_published_before_process',
      '2.11-timeout_bounds_parked_boundary',
      '2.12-timeout_bounds_two_parked_boundaries',
      '2.13-budget_bounds_parked_boundary_after_any_throwable',
      // BG-23: the worker reserves on THIS server's counter, not the first server's
      '3.1-upload_counter_follows_the_booted_server',
      // BG-22: the Sealing pass decorates deferred responses at settlement
      '4.1-sealing_decorates_deferred_success',
      '4.2-sealing_decorates_error_answers',
      '4.3-shipped_etag_compression_seal_deferred',
      '4.4-throwing_seal_reaches_boundaries',
      // BG-24: records carry the bound port as their instance (appended last — indexes stay stable)
      '3.2-records_carry_the_booted_instance',
      // FEAT-1: the AccessLog middleware writes one line per request, cancelled ones included (appended last)
      '5.1-access_log_lines_per_outcome',
      '5.2-access_log_cancelled_and_timeout',
      // H-HSC-5: the snapshot keeps its own head once the live Request drops its copy
      '5.3-snapshot_keeps_own_head',
      // H-HSC-5: an SSE stream keeps reading its route's live Request
      '5.4-sse_keeps_route_request',
      // H-HSC-6: an HTTP/1.1 connection parks one deferral at a time — the
      //   requests pipelined behind it wait and are answered in order
      '6.1-pipelined_answers_in_order',
      '6.2-one_park_per_connection',
      '6.3-sse_handoff_discards_held_bytes',
      '6.4-connection_close_ends_pipeline',
      '6.5-abandoned_deferral_closes',
      '6.6-second_park_answered_after_another_connection',
      // ENC-1: a deferral honours `Connection: close` — inline completion
      //   included — as the synchronous answer does (appended last)
      '7.1-inline_close_ends_pipeline',
      '7.2-inline_close_under_backpressure',
      '7.3-inline_throw_close',
      '7.4-parked_close_carries_header',
      '7.5-inline_keep_alive_stays_open',
      // RTR-18: a handler reached from deferred work reads its own request's
      //   Route state — behind a deferring route or global middleware, on a
      //   Router warmed inside a deferral, across wait() and nested defer()
      //   (appended last)
      '8.1-route_middleware_deferral_reads_own_params',
      '8.2-global_middleware_deferral_reads_own_params',
      '8.3-router_warmed_in_deferral_reads_own_params',
      '8.4-deferred_routing_state_survives_wait',
      '8.5-deferred_routing_chain_survives_wait',
      '8.6-deferred_static_route_scrubs_params',
      '8.7-nested_deferral_binds_generation_route',
      '8.8-deferred_routing_chain_settles_once',
      // RTR-19: an entry a handler writes into the route params lives for
      //   its request only — another client's static request never reads
      //   it, routed synchronously or inside a deferral (appended last)
      '9.1-static_writer_params_stay_with_their_request',
      '9.2-deferred_routing_scrubs_static_writer_params',
      // 1.4.0: the deferring mode of `Authentication` — guards resolve on
      //   the deferral snapshot, a credential-less request is answered
      //   synchronously, the guard chain is bounded (appended last)
      '10.1-authentication_mode_resolves_on_snapshot',
      '10.2-authentication_mode_bounds_the_guard_chain',
      '10.3-stacked_authentication_modes_share_one_snapshot',
      '10.4-authentication_mode_nests_under_foreign_deferral',
      '10.5-authentication_mode_carries_rotated_cookies_on_error',
      '10.6-authentication_mode_keeps_secure_headers',
      // 1.4.0: S3 from a request handler — a deferral parked on the store
      //   leaves the worker answering, under the in-flight budget too
      //   (appended last)
      '11.1-s3_resource_parks_while_worker_answers',
      // RES-13: the budget re-arms on every expiry — work that catches the
      //   Timeout and parks again is interrupted again (appended last)
      '12.1-budget_rearms_after_a_caught_timeout',
      // RES-15: on the errored path, a seal that parks is bounded by the
      //   boundary walk's deadline (appended last)
      '12.2-errored_seal_is_bounded',
      // 1.4.0: the guard bound ends with its generation — a chain parked on
      //   an application Fiber past it is never interrupted (appended last)
      '10.7-authentication_mode_bound_ends_with_its_generation',
      // # Response::sleep(): a timer-parked deferral never blocks the worker
      '13.1-sleep_parks_without_blocking',
      // # 1.6.0: opt-in Eviction lifecycle, RSRC-24/RSRC-25 and grace/boundary guards
      '14.1-work_ends_by_itself_after_its_client_left',
      // # 1.6.0 guard: deferrals that wait for the only connection take their turns
      '14.2-transactions_take_turns_on_one_connection',
      // # 1.6.0: the Fiber of a client that left is never lent to the next deferral
      '14.3-destroyed_fiber_is_not_lent_again',
      // # 1.6.0: work that retries inside a transaction whose client left ends, and commits nothing
      '14.4-abandoned_transaction_ends',
      // # 1.6.0: SecureHeaders seals deferred responses with a custom permissionsPolicy
      '14.5-deferred_custom_permissions_policy',
      // # 1.6.0: SecureHeaders preserves handler-set Content-Security-Policy on sync and deferred responses
      '14.6-deferred_preserve_csp'
   ]
);
