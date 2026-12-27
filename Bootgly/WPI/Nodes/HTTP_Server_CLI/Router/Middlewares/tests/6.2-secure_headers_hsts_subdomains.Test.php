<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Type;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\SecureHeaders;


return new Test(
   description: 'SecureHeaders hstsIncludeSubDomains controls the HSTS includeSubDomains directive across process() and seal()',
   test: new Assertions(Case: function (): Generator {
      $createMocks = require __DIR__ . '/0.mock.php';
      $passthrough = static fn (object $Request, object $Response): object => $Response;

      // @ 1. Default keeps includeSubDomains enabled
      [$Request, $Response] = $createMocks();
      $Default = new SecureHeaders;
      $Result = $Default->process($Request, $Response, $passthrough);
      yield new Assertion(
         description: 'Default constructor exposes hstsIncludeSubDomains=true and includes includeSubDomains',
      )
         ->expect([
            $Default->hstsIncludeSubDomains,
            $Result->Header->get('Strict-Transport-Security'),
         ])
         ->to->be([
            true,
            'max-age=31536000; includeSubDomains',
         ])
         ->assert();

      // @ 2. Named hstsIncludeSubDomains: false omits includeSubDomains
      [$Request, $Response] = $createMocks();
      $NoSub = new SecureHeaders(hstsIncludeSubDomains: false);
      $Result = $NoSub->process($Request, $Response, $passthrough);
      yield new Assertion(
         description: 'hstsIncludeSubDomains: false emits max-age only',
      )
         ->expect([
            $NoSub->hstsIncludeSubDomains,
            $Result->Header->get('Strict-Transport-Security'),
         ])
         ->to->be([
            false,
            'max-age=31536000',
         ])
         ->assert();

      // @ 3. Custom hstsMaxAge + hstsIncludeSubDomains: false
      [$Request, $Response] = $createMocks();
      $Custom = new SecureHeaders(hstsMaxAge: 600, hstsIncludeSubDomains: false);
      $Result = $Custom->process($Request, $Response, $passthrough);
      yield new Assertion(
         description: 'Custom hstsMaxAge with hstsIncludeSubDomains: false emits custom max-age only',
      )
         ->expect($Result->Header->get('Strict-Transport-Security'))
         ->to->be('max-age=600')
         ->assert();

      // @ 4. Fifth positional argument disables includeSubDomains
      [$Request, $Response] = $createMocks();
      $Positional = new SecureHeaders("default-src 'self'", true, 1200, 'camera=()', false);
      $Result = $Positional->process($Request, $Response, $passthrough);
      yield new Assertion(
         description: 'Fifth positional argument disables includeSubDomains',
      )
         ->expect([
            $Positional->hstsIncludeSubDomains,
            $Result->Header->get('Strict-Transport-Security'),
         ])
         ->to->be([
            false,
            'max-age=1200',
         ])
         ->assert();

      // @ 5. hsts: false still omits HSTS regardless of hstsIncludeSubDomains
      [$Request, $Response] = $createMocks();
      $Off = new SecureHeaders(hsts: false, hstsIncludeSubDomains: false);
      $Result = $Off->process($Request, $Response, $passthrough);
      yield new Assertion(
         description: 'hsts: false omits Strict-Transport-Security even with hstsIncludeSubDomains: false',
      )
         ->expect($Result->Header->get('Strict-Transport-Security'))
         ->to->be(Type::Null)
         ->assert();

      // @ 6. Deferred seal() honors hstsIncludeSubDomains: false
      $RealRequest = new Request;
      $RealResponse = new Response;
      $Deferred = new SecureHeaders(hstsMaxAge: 86400, hstsIncludeSubDomains: false);
      $Deferred->seal($RealRequest, $RealResponse);
      yield new Assertion(
         description: 'Deferred seal() stamps max-age without includeSubDomains when disabled',
      )
         ->expect($RealResponse->Header->get('Strict-Transport-Security'))
         ->to->be('max-age=86400')
         ->assert();
   })
);
