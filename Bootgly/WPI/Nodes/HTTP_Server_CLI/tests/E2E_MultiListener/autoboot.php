<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\E2E_MultiListener;


use const BOOTGLY_ROOT_DIR;
use function define;
use function defined;
use function getmypid;
use function usleep;

use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Suite;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs\Listener;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


require_once __DIR__ . '/../HTTP2/Client.php';


return new Suite(
   // * Config
   autoBoot: function (Suite|null $Suite = null): true {
      Display::show(Display::NONE);

      $savedContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : [];
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $oldDecoders = TCP_Server_CLI::$Decoders;
      $OldProtocols = TCP_Server_CLI::$Protocols;
      $oldListenerProtocols = TCP_Server_CLI::$ListenerProtocols;
      $OldHTTPProtocols = HTTP_Server_CLI::$protocols;
      $oldModes = HTTP_Server_CLI::$modes;
      $oldHTTP2 = HTTP_Server_CLI::$enableHTTP2;
      $oldHealth = HTTP_Server_CLI::$health;
      $oldHealths = HTTP_Server_CLI::$healths;
      $oldPorts = HTTP_Server_CLI::$ports;
      $OldEncoder = HTTP_Server_CLI::$Encoder ?? null;

      if ( ! defined('BOOTGLY_PROJECT') ) {
         // ! A copy: the suites of one process share it, and some cases write in it
         $projectFile = BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/fixtures/demo_project.php';
         $TestProject = require $projectFile;
         define('BOOTGLY_PROJECT', $TestProject);
      }

      $TLS = [
         'local_cert' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem',
         'local_pk' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem',
         'verify_peer' => false,
      ];

      // @ Boot ONE HTTP_Server_CLI (2 workers) with 4 simultaneous listeners:
      //   8111: plain Auto (HTTP/1.1 + h2c)
      //   8112: TLS HTTP1 (HTTPS HTTP/1.1 only, ALPN http/1.1)
      //   8113: TLS Auto (HTTPS HTTP/2 ALPN + HTTP/1.1)
      //   8114: plain HTTP2 (h2c only — non-H2 draws GOAWAY(PROTOCOL_ERROR))
      $HTTP_Server_CLI = new HTTP_Server_CLI(Mode: Modes::Test);
      $HTTP_Server_CLI->configure(new Configs(
         host: '127.0.0.1',
         port: 8111,
         workers: 2,
         protocols: Protocols::Auto,
         health: '/health',
         Listeners: [
            new Listener(
               port: 8112,
               // ! Deliberately pass `h2,http/1.1` under `Protocols::HTTP1` to prove
               //   `adopt()` strips `h2` so TLS HTTP/1-only never negotiates ALPN `h2`.
               secure: $TLS + ['alpn_protocols' => 'h2,http/1.1'],
               protocols: Protocols::HTTP1
            ),
            new Listener(
               port: 8113,
               secure: $TLS,
               protocols: Protocols::Auto
            ),
            new Listener(
               port: 8114,
               protocols: Protocols::HTTP2
            ),
         ]
      ));
      $cachedHits = 0;
      $HTTP_Server_CLI->on(
         Events::RequestReceived,
         function ($Request, Response $Response) use (&$cachedHits): Response {
            if ($Request->URL === '/cached') {
               $cachedHits++;
               $Response->cache = 60;

               return $Response->send(
                  "scheme={$Request->scheme};hits={$cachedHits};worker=" . getmypid()
               );
            }

            return $Response->send(
               "method={$Request->method};uri={$Request->URI};protocol={$Request->protocol};scheme={$Request->scheme}"
            );
         }
      );
      HTTP_Server_CLI::$Encoder = new Encoder_;

      $HTTP_Server_CLI->start();
      usleep(450_000);

      try {
         $Suite->autoboot(__DIR__);
         $Suite->autoinstance(true);
         $Suite->summarize();
      }
      finally {
         $HTTP_Server_CLI->Process->stopping = true;
         $HTTP_Server_CLI->Process->Children->terminate();
         $HTTP_Server_CLI->Process->State->clean();

         TCP_Server_CLI::$context = $savedContext;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $oldDecoders;
         TCP_Server_CLI::$Protocols = $OldProtocols;
         TCP_Server_CLI::$ListenerProtocols = $oldListenerProtocols;
         HTTP_Server_CLI::$protocols = $OldHTTPProtocols;
         HTTP_Server_CLI::$modes = $oldModes;
         HTTP_Server_CLI::$enableHTTP2 = $oldHTTP2;
         HTTP_Server_CLI::$health = $oldHealth;
         HTTP_Server_CLI::$healths = $oldHealths;
         HTTP_Server_CLI::$ports = $oldPorts;
         if ($OldEncoder !== null) {
            HTTP_Server_CLI::$Encoder = $OldEncoder;
         }
      }

      return true;
   },
   autoReport: true,
   suiteName: __NAMESPACE__,
   exitOnFailure: false,
   // * Data
   tests: [
      '1.1-mixed_protocols_four_listeners',
      '1.2-autotls_secondary_listener',
      '1.3-scoped_health_and_request_port',
   ]
);
