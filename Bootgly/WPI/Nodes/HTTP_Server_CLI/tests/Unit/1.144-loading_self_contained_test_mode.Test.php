<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI;


use Generator;
use ReflectionMethod;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;


return new Test(
   description: 'HTTP_Server_CLI::loading() skips index-based E2E boot for self-contained Modes::Test suites (preserving Encoder_ and Upgrades)',
   test: new Assertions(Case: function (): Generator {
      $savedEncoder = isSet(HTTP_Server_CLI::$Encoder) ? HTTP_Server_CLI::$Encoder : null;
      $savedDecoder = TCP_Server_CLI::$Decoder;
      $savedProtocols = TCP_Server_CLI::$Protocols;
      $savedApplication = HTTP_Server_CLI::$Application;
      $savedUpgrades = HTTP_Server_CLI::$Upgrades;
      $savedHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $savedSuite = isSet(SAPI::$Suite) ? SAPI::$Suite : null;
      $savedTests = isSet(SAPI::$Tests) ? SAPI::$Tests : null;

      try {
         HTTP_Server_CLI::$Upgrades = [];
         SAPI::$Tests = [];

         $Server = new HTTP_Server_CLI(Mode: Modes::Test);
         $Server->on(
            Events::RequestReceived,
            static fn ($Request, Response $Response): Response => $Response->send('ok')
         );
         $ProductionEncoder = new Encoder_;
         HTTP_Server_CLI::$Encoder = $ProductionEncoder;

         $Loading = new ReflectionMethod($Server, 'loading');
         $Loading->invoke($Server);

         yield (new Assertion(description: 'loading() preserves production Encoder_, skips E2E pretest(), and leaves Upgrades clean'))
            ->expect(
               HTTP_Server_CLI::$Encoder === $ProductionEncoder
               && HTTP_Server_CLI::$Upgrades === []
               && isSet(SAPI::$Tests[HTTP_Server_CLI::class]) === false
            )
            ->to->be(true)
            ->assert();
      }
      finally {
         if ($savedEncoder !== null) {
            HTTP_Server_CLI::$Encoder = $savedEncoder;
         }
         TCP_Server_CLI::$Decoder = $savedDecoder;
         TCP_Server_CLI::$Protocols = $savedProtocols;
         HTTP_Server_CLI::$Application = $savedApplication;
         HTTP_Server_CLI::$Upgrades = $savedUpgrades;
         if ($savedHandler !== null) {
            SAPI::$Handler = $savedHandler;
         }
         if ($savedSuite !== null) {
            SAPI::$Suite = $savedSuite;
         }
         if ($savedTests !== null) {
            SAPI::$Tests = $savedTests;
         }
      }
   })
);
