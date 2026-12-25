<?php


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Type;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\SecureHeaders;


return new Test(
   description: 'It should set all security headers on the response',
   test: new Assertions(Case: function (): Generator {
      // !
      $createMocks = require __DIR__ . '/0.mock.php';
      $passthrough = function (object $Request, object $Response): object {
         return $Response;
      };

      // @ Test 1: All default security headers are set
      [$Request, $Response] = $createMocks();
      $SecureHeaders = new SecureHeaders;
      $Result = $SecureHeaders->process($Request, $Response, $passthrough);
      yield new Assertion(
         description: 'X-Content-Type-Options should be nosniff',
      )
         ->expect($Result->Header->get('X-Content-Type-Options'))
         ->to->be('nosniff')
         ->assert();

      yield new Assertion(
         description: 'X-Frame-Options should be SAMEORIGIN',
      )
         ->expect($Result->Header->get('X-Frame-Options'))
         ->to->be('SAMEORIGIN')
         ->assert();

      yield new Assertion(
         description: 'X-XSS-Protection should be 1; mode=block',
      )
         ->expect($Result->Header->get('X-XSS-Protection'))
         ->to->be('1; mode=block')
         ->assert();

      yield new Assertion(
         description: 'Referrer-Policy should be strict-origin-when-cross-origin',
      )
         ->expect($Result->Header->get('Referrer-Policy'))
         ->to->be('strict-origin-when-cross-origin')
         ->assert();

      yield new Assertion(
         description: 'Content-Security-Policy should default to self',
      )
         ->expect($Result->Header->get('Content-Security-Policy'))
         ->to->be("default-src 'self'")
         ->assert();

      yield new Assertion(
         description: 'Permissions-Policy should restrict camera, microphone, geolocation',
      )
         ->expect($Result->Header->get('Permissions-Policy'))
         ->to->be('camera=(), microphone=(), geolocation=()')
         ->assert();

      // @ Test 2: HSTS header is set by default
      yield new Assertion(
         description: 'HSTS should be enabled by default with 1 year max-age',
      )
         ->expect($Result->Header->get('Strict-Transport-Security'))
         ->to->be('max-age=31536000; includeSubDomains')
         ->assert();

      // @ Test 3: HSTS disabled removes the header
      [$Request, $Response] = $createMocks();
      $SecureHeaders = new SecureHeaders(hsts: false);
      $Result = $SecureHeaders->process($Request, $Response, $passthrough);
      yield new Assertion(
         description: 'HSTS should not be set when disabled',
      )
         ->expect($Result->Header->get('Strict-Transport-Security'))
         ->to->be(Type::Null)
         ->assert();

      // @ Test 4: Custom CSP
      [$Request, $Response] = $createMocks();
      $SecureHeaders = new SecureHeaders(
         contentSecurityPolicy: "default-src 'self'; script-src 'self' cdn.example.com"
      );
      $Result = $SecureHeaders->process($Request, $Response, $passthrough);
      yield new Assertion(
         description: 'Custom CSP should be applied',
      )
         ->expect($Result->Header->get('Content-Security-Policy'))
         ->to->be("default-src 'self'; script-src 'self' cdn.example.com")
         ->assert();

      // @ Test 5: Positional 3-arg callers preserve the default Permissions-Policy
      [$Request, $Response] = $createMocks();
      $SecureHeaders = new SecureHeaders("default-src 'none'", false, 600);
      $Result = $SecureHeaders->process($Request, $Response, $passthrough);
      yield new Assertion(
         description: 'Positional 3-arg constructor keeps the default Permissions-Policy',
      )
         ->expect([
            $SecureHeaders->permissionsPolicy,
            $Result->Header->get('Permissions-Policy'),
            $Result->Header->get('Content-Security-Policy'),
            $Result->Header->get('Strict-Transport-Security'),
         ])
         ->to->be([
            'camera=(), microphone=(), geolocation=()',
            'camera=(), microphone=(), geolocation=()',
            "default-src 'none'",
            null,
         ])
         ->assert();

      // @ Test 6: Custom Permissions-Policy (named and 4th positional)
      [$Request, $Response] = $createMocks();
      $policy = 'camera=(self), microphone=(), geolocation=(self "https://maps.example.com")';
      $SecureHeaders = new SecureHeaders(permissionsPolicy: $policy);
      $Result = $SecureHeaders->process($Request, $Response, $passthrough);
      yield new Assertion(
         description: 'Custom permissionsPolicy is exposed and stamped verbatim',
      )
         ->expect([
            $SecureHeaders->permissionsPolicy,
            $Result->Header->get('Permissions-Policy'),
         ])
         ->to->be([$policy, $policy])
         ->assert();

      [$Request, $Response] = $createMocks();
      $SecureHeaders = new SecureHeaders("default-src 'self'", true, 31536000, 'fullscreen=(self)');
      $Result = $SecureHeaders->process($Request, $Response, $passthrough);
      yield new Assertion(
         description: 'Fourth positional argument configures permissionsPolicy',
      )
         ->expect($Result->Header->get('Permissions-Policy'))
         ->to->be('fullscreen=(self)')
         ->assert();

      // @ Test 7: Deferred seal() stamps the configured Permissions-Policy
      $RealRequest = new Request;
      $RealResponse = new Response;
      $SecureHeaders = new SecureHeaders(permissionsPolicy: 'autoplay=(self)');
      $SecureHeaders->seal($RealRequest, $RealResponse);
      yield new Assertion(
         description: 'Deferred seal() stamps the configured Permissions-Policy',
      )
         ->expect($RealResponse->Header->get('Permissions-Policy'))
         ->to->be('autoplay=(self)')
         ->assert();

      // @ Test 8: Embedded HTAB is allowed; empty, whitespace-only, leading/trailing OWS, C0, DEL, and non-ASCII obs-text are refused
      [$Request, $Response] = $createMocks();
      $htabPolicy = "camera=(),\tmicrophone=()";
      $SecureHeaders = new SecureHeaders(permissionsPolicy: $htabPolicy);
      $Result = $SecureHeaders->process($Request, $Response, $passthrough);
      yield new Assertion(
         description: 'Embedded HTAB inside a visible ASCII Permissions-Policy is accepted verbatim',
      )
         ->expect($Result->Header->get('Permissions-Policy'))
         ->to->be($htabPolicy)
         ->assert();

      $rejected = [];
      foreach ([
         'empty' => '',
         'spaces' => '   ',
         'tab' => "\t",
         'leading_space' => ' camera=()',
         'trailing_space' => 'camera=() ',
         'leading_trailing_tab' => "\tcamera=()\t",
         'cr' => "camera=()\r",
         'lf' => "camera=()\n",
         'crlf' => "camera=()\r\nX-Injected: 1",
         'nul' => "camera=()\0",
         'soh' => "camera=()\x01",
         'vtab' => "camera=()\x0b",
         'ff' => "camera=()\x0c",
         'esc' => "camera=()\x1b",
         'del' => "camera=()\x7f",
         'nbsp_utf8' => "\xC2\xA0",
         'obs_text_80' => "camera=()\x80",
         'obs_text_ff' => "camera=()\xFF",
      ] as $label => $bad) {
         try {
            new SecureHeaders(permissionsPolicy: $bad);
            $rejected[$label] = 'accepted';
         }
         catch (InvalidArgumentException) {
            $rejected[$label] = 'rejected';
         }
      }
      yield new Assertion(
         description: 'Empty, padded, C0/CR/LF/NUL/DEL, and non-ASCII obs-text values throw InvalidArgumentException',
      )
         ->expect($rejected)
         ->to->be([
            'empty' => 'rejected',
            'spaces' => 'rejected',
            'tab' => 'rejected',
            'leading_space' => 'rejected',
            'trailing_space' => 'rejected',
            'leading_trailing_tab' => 'rejected',
            'cr' => 'rejected',
            'lf' => 'rejected',
            'crlf' => 'rejected',
            'nul' => 'rejected',
            'soh' => 'rejected',
            'vtab' => 'rejected',
            'ff' => 'rejected',
            'esc' => 'rejected',
            'del' => 'rejected',
            'nbsp_utf8' => 'rejected',
            'obs_text_80' => 'rejected',
            'obs_text_ff' => 'rejected',
         ])
         ->assert();
   })
);
