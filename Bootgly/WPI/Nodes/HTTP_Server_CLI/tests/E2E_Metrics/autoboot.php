<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\E2E_Metrics;


use const BOOTGLY_ROOT_DIR;
use const STREAM_CLIENT_CONNECT;
use function define;
use function defined;
use function fclose;
use function feof;
use function fread;
use function fwrite;
use function preg_match;
use function preg_match_all;
use function stream_context_create;
use function stream_get_meta_data;
use function stream_set_timeout;
use function stream_socket_client;
use function strlen;
use function strncmp;
use function strpos;
use function substr;
use function usleep;
use Closure;

use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Process\Events as Worker;
use Bootgly\ACI\Tests\Suite;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Access;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middleware;


/**
 * The built-in metrics endpoint, live: a TLS server with two workers, the
 * production encoder, a token policy, a middleware that refuses every request
 * and an application handler that would answer `/metrics` itself. The specs
 * are self-contained clients of it.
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

      // ! The scrapers' credential (an RFC 6750 b64token of 64 characters)
      $token = 'e2e0metrics0token0e2e0metrics0token0e2e0metrics0token0e2e0metric';
      // ? 8107 — 8081-8097 belong to the other E2E suites, 8098-8106 to
      //   ACME, DualStack, Idle, Deferred, MCP and DNS; 8108 is the recycle
      //   spec's own server.
      $port = 8107;

      $Encoder = HTTP_Server_CLI::$Encoder;
      $savedContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : [];
      $savedDecoder = TCP_Server_CLI::$Decoder;
      $savedProtocols = TCP_Server_CLI::$Protocols;
      $savedMetrics = HTTP_Server_CLI::$metrics;
      $savedHealth = HTTP_Server_CLI::$health;
      $savedAccess = HTTP_Server_CLI::$Access;
      $savedCensus = HTTP_Server_CLI::$Census;
      // ! The workers' console stays off, as this process's: 1.10 takes the
      //   snapshot directory away on purpose, and the warning each worker
      //   logs about it would land in the output of the run
      $Quiet = static function (): void {
         Display::show(Display::NONE);
      };
      $HTTP_Server_CLI = new HTTP_Server_CLI(Mode: Modes::Test);
      try {
         Emitter::$Instance->listen(Worker::Boot, $Quiet);
         $HTTP_Server_CLI->configure(new HTTP_Server_CLI\Configs(
            host: '0.0.0.0',
            port: $port,
            workers: 2,
            secure: [
               'local_cert' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem',
               'local_pk' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem',
               'verify_peer' => false,
            ],
            health: '/health',
            metrics: '/metrics',
            Access: new Access(token: $token)
         ));
         // ! An application route on the endpoint's own path: never reached
         $HTTP_Server_CLI->on(
            Events::RequestReceived,
            function (Request $Request, Response $Response): Response {
               return $Response(body: 'app');
            }
         );
         // ! A middleware that refuses every request it sees
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Middlewares->pipe(new class implements Middleware {
            public function process (object $Request, object $Response, Closure $Next): object
            {
               /** @var Response $Response */
               return $Response(code: 401, body: 'blocked by middleware');
            }
         });
         // ! The production pipeline
         HTTP_Server_CLI::$Encoder = new Encoder_;

         $HTTP_Server_CLI->start();
         // @ Let both forked workers bind and write their first snapshot
         usleep(600_000);

         // ! One request over TLS, `Connection: close`: the raw response
         $Send = static function (string $head) use ($port): string {
            $Context = stream_context_create(['ssl' => [
               'verify_peer' => false,
               'verify_peer_name' => false,
            ]]);
            $Client = @stream_socket_client(
               "tls://127.0.0.1:{$port}", $code, $message, 5, STREAM_CLIENT_CONNECT, $Context
            );
            if ($Client === false) {
               return '';
            }
            stream_set_timeout($Client, 5);
            fwrite($Client, "{$head}Host: localhost\r\nConnection: close\r\n\r\n");
            // @@ Read up to the end of the body (`Content-Length`) — a TLS
            //   peer's close is not awaited; a HEAD answer is its head
            $raw = '';
            $bodiless = strncmp($head, 'HEAD ', 5) === 0;
            while (feof($Client) === false) {
               $chunk = fread($Client, 65536);
               if ($chunk === false || $chunk === '') {
                  if (stream_get_meta_data($Client)['timed_out']) {
                     break;
                  }
                  continue;
               }
               $raw .= $chunk;

               $at = strpos($raw, "\r\n\r\n");
               if ($at === false) {
                  continue;
               }
               $length = preg_match('/^Content-Length:[ \t]*(\d+)/mi', substr($raw, 0, $at), $Sized) === 1
                  ? (int) $Sized[1]
                  : null;
               if ($bodiless || ($length !== null && strlen($raw) - ($at + 4) >= $length)) {
                  break;
               }
            }
            fclose($Client);

            return $raw;
         };
         // ! A response split: [status, head, body]
         $Split = static function (string $raw): array {
            $at = strpos($raw, "\r\n\r\n");
            $head = $at === false ? $raw : substr($raw, 0, $at);
            $body = $at === false ? '' : substr($raw, $at + 4);
            $status = preg_match('#^HTTP/1\.1 (\d{3})#', $head, $Match) === 1 ? (int) $Match[1] : 0;

            return [$status, $head, $body];
         };
         // ! The sum of a metric's samples in a Prometheus text body
         //   (optionally only the samples whose labels contain `$labels`)
         $Sum = static function (string $body, string $name, string $labels = ''): float {
            preg_match_all('/^' . $name . '(\{[^}]*\})? ([^ \n]+)$/m', $body, $Matches);
            $sum = 0.0;
            foreach ($Matches[2] as $i => $value) {
               if ($labels !== '' && strpos($Matches[1][$i], $labels) === false) {
                  continue;
               }
               $sum += (float) $value;
            }

            return $sum;
         };
         // ! The distinct `pid` labels of a metric
         $PIDs = static function (string $body, string $name): array {
            preg_match_all('/^' . $name . '\{[^}]*pid="(\d+)"[^}]*\} /m', $body, $Matches);
            $PIDs = [];
            foreach ($Matches[1] as $PID) {
               $PIDs[(int) $PID] = true;
            }

            return $PIDs;
         };

         $GLOBALS['BOOTGLY_METRICS_E2E'] = [
            'Server' => $HTTP_Server_CLI,
            'port' => $port,
            'token' => $token,
            'Send' => $Send,
            'Split' => $Split,
            'Sum' => $Sum,
            'PIDs' => $PIDs,
            // ? Seconds after which every worker has rewritten its snapshot
            'settle' => 6,
         ];

         // @ Run the self-contained client specs against the live server.
         $Suite->autoboot(__DIR__);
         $Suite->autoinstance(true);
         $Suite->summarize();
      }
      finally {
         // @ Teardown: terminate the workers, release the state lock and remove
         //   the snapshot directory, so the next suite starts clean.
         $HTTP_Server_CLI->Process->stopping = true;
         $HTTP_Server_CLI->Process->Children->terminate();
         HTTP_Server_CLI::$Census?->remove();
         $HTTP_Server_CLI->Process->State->clean();

         Emitter::$Instance->forget(Worker::Boot, $Quiet);
         TCP_Server_CLI::$context = $savedContext;
         TCP_Server_CLI::$Decoder = $savedDecoder;
         TCP_Server_CLI::$Protocols = $savedProtocols;
         HTTP_Server_CLI::$Encoder = $Encoder;
         HTTP_Server_CLI::$metrics = $savedMetrics;
         HTTP_Server_CLI::$health = $savedHealth;
         HTTP_Server_CLI::$Access = $savedAccess;
         HTTP_Server_CLI::$Census = $savedCensus;
         SAPI::$Middlewares = new Middlewares;
         unset($GLOBALS['BOOTGLY_METRICS_E2E']);
      }

      return true;
   },
   autoReport: true,
   suiteName: __NAMESPACE__,
   exitOnFailure: false,
   // ! PHP 8.5's tracing JIT crashes the worker after ~20 scrapes with SIGSEGV
   //   (PHP-7 engine defect): run this suite with the JIT off until fixed
   JIT: false,
   // * Data
   tests: [
      '1.1-scrape_merges_workers',
      '1.2-scrape_before_pipeline',
      '1.3-scrape_refused',
      '1.4-scrape_head_json',
      '1.5-lifecycle_counts',
      '1.6-storage_layout',
      '1.7-h2_scrape',
      '1.8-recycle_monotonic',
      '1.9-scrape_monotonic',
      // # 1.4.0: a scrape whose own snapshot write fails answers 503
      '1.10-scrape_write_failure'
   ]
);
