<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2_TLS_Only;


use const BOOTGLY_ROOT_DIR;
use function define;
use function defined;
use function usleep;

use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Suite;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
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
      $OldProtocols = TCP_Server_CLI::$Protocols;
      $OldHTTPProtocols = HTTP_Server_CLI::$protocols;
      $oldHTTP2 = HTTP_Server_CLI::$enableHTTP2;
      $oldHealth = HTTP_Server_CLI::$health;
      $OldEncoder = HTTP_Server_CLI::$Encoder ?? null;
      $savedHandshakeTimeout = HTTP_Server_CLI::$handshakeTimeout;
      $savedMaxPendingHandshakes = HTTP_Server_CLI::$maxPendingHandshakes;
      HTTP_Server_CLI::$handshakeTimeout = 0.75;
      HTTP_Server_CLI::$maxPendingHandshakes = 2;

      if ( ! defined('BOOTGLY_PROJECT') ) {
         // ! A copy: the suites of one process share it, and some cases write in it
         $projectFile = BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/fixtures/demo_project.php';
         $TestProject = require $projectFile;
         define('BOOTGLY_PROJECT', $TestProject);
      }

      // @ Boot a TLS HTTP/2-only server (Protocols::HTTP2) on 0.0.0.0:8110
      $HTTP_Server_CLI = new HTTP_Server_CLI(Mode: Modes::Test);
      $HTTP_Server_CLI->configure(new HTTP_Server_CLI\Configs(
         host: '0.0.0.0',
         port: 8110,
         workers: 1,
         secure: [
            'local_cert' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem',
            'local_pk' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem',
            'verify_peer' => false,
         ],
         protocols: Protocols::HTTP2
      ));
      $HTTP_Server_CLI->on(
         Events::RequestReceived,
         function ($Request, Response $Response): Response {
            return $Response->send(
               "method={$Request->method};uri={$Request->URI};protocol={$Request->protocol};scheme={$Request->scheme}"
            );
         }
      );
      HTTP_Server_CLI::$Encoder = new Encoder_;

      $HTTP_Server_CLI->start();
      usleep(400000);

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
         TCP_Server_CLI::$Protocols = $OldProtocols;
         HTTP_Server_CLI::$protocols = $OldHTTPProtocols;
         HTTP_Server_CLI::$enableHTTP2 = $oldHTTP2;
         HTTP_Server_CLI::$health = $oldHealth;
         if ($OldEncoder !== null) {
            HTTP_Server_CLI::$Encoder = $OldEncoder;
         }
         HTTP_Server_CLI::$handshakeTimeout = $savedHandshakeTimeout;
         HTTP_Server_CLI::$maxPendingHandshakes = $savedMaxPendingHandshakes;
      }

      return true;
   },
   autoReport: true,
   suiteName: __NAMESPACE__,
   exitOnFailure: false,
   // * Data
   tests: [
      '1.1-alpn_h2_only',
   ]
);
