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
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middleware\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\CORS;


return new Test(
   description: 'CORS should answer problem+json refusals when Accept prefers JSON, keep text otherwise, and honor Fallback',
   test: new Assertions(Case: function (): Generator {
      // !
      $createMocks = require __DIR__ . '/0.mock.php';
      $passthrough = static function (object $Request, object $Response): object {
         $Response->Body->raw = 'handler executed';

         return $Response;
      };
      $expectedProblem = '{"type":"about:blank","title":"Forbidden","status":403,"detail":"Origin not allowed"}';

      // # 1: Default negotiated refusal — JSON-preferring clients get RFC 9457 problem+json
      $jsonAccepts = [
         'application/json',
         'application/problem+json',
         'application/vnd.api+json',
         'application/json, text/plain, */*',
         'text/html;q=0.5, application/json;q=0.9',
      ];
      foreach ($jsonAccepts as $accept) {
         $called = false;
         [$Request, $Response] = $createMocks(requestHeaders: [
            'Origin' => 'https://evil.example.com',
            'Accept' => $accept,
         ]);
         $CORS = new CORS(
            origins: ['https://app.example.com'],
            expose: ['X-Request-Id']
         );
         $Result = $CORS->process($Request, $Response, static function (object $Request, object $Response) use (&$called): object {
            $called = true;

            return $Response;
         });

         yield new Assertion(description: "Disallowed origin with Accept '{$accept}' answers 403 problem+json")
            ->expect(
               $called === false
               && $Result->code === 403
               && $Result->Header->get('Content-Type') === Refusal::CONTENT_TYPE
               && $Result->Body->raw === $expectedProblem
            )
            ->to->be(true)
            ->assert();

         yield new Assertion(description: "Disallowed origin with Accept '{$accept}' sets Vary: Origin, Accept and no ACAO/expose headers")
            ->expect(
               $Result->Header->get('Vary') === 'Origin, Accept'
               && $Result->Header->get('Access-Control-Allow-Origin') === null
               && $Result->Header->get('Access-Control-Allow-Methods') === null
               && $Result->Header->get('Access-Control-Allow-Headers') === null
               && $Result->Header->get('Access-Control-Expose-Headers') === null
            )
            ->to->be(true)
            ->assert();
      }

      // # 2: Default negotiated refusal — non-JSON / browser / curl / absent Accept keeps text body
      $textAccepts = [
         'absent' => null,
         'wildcard' => '*/*',
         'application wildcard' => 'application/*',
         'browser default' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
         'html preferred' => 'text/html;q=0.9, application/json;q=0.5',
         'json rejected' => 'application/json;q=0',
      ];
      foreach ($textAccepts as $label => $accept) {
         $headers = ['Origin' => 'https://evil.example.com'];
         if ($accept !== null) {
            $headers['Accept'] = $accept;
         }
         [$Request, $Response] = $createMocks(requestHeaders: $headers);
         $CORS = new CORS(origins: ['https://app.example.com']);
         $Result = $CORS->process($Request, $Response, $passthrough);

         yield new Assertion(description: "Disallowed origin with {$label} Accept keeps plain text body and Vary: Origin, Accept")
            ->expect(
               $Result->code === 403
               && $Result->Header->get('Content-Type') === null
               && $Result->Body->raw === 'Origin not allowed'
               && $Result->Header->get('Vary') === 'Origin, Accept'
               && $Result->Header->get('Access-Control-Allow-Origin') === null
            )
            ->to->be(true)
            ->assert();
      }

      // # 3: Custom Fallback returning a Response — takes precedence over Accept: application/json,
      //   primed 403, Vary: Origin stamped, status normalized to 403, no forced Vary: Accept
      $seen = [];
      $Fallback = static function (object $Request, object $Response) use (&$seen): object {
         $seen = [
            'code' => $Response->code,
            'vary' => $Response->Header->get('Vary'),
            'acao' => $Response->Header->get('Access-Control-Allow-Origin'),
         ];
         $Response->Header->set('Content-Type', 'application/json');

         return $Response(code: 200, body: '{"error":"origin_blocked"}');
      };
      [$Request, $Response] = $createMocks(requestHeaders: [
         'Origin' => 'https://evil.example.com',
         'Accept' => 'application/json',
      ]);
      $CORS = new CORS(origins: ['https://app.example.com'], Fallback: $Fallback);
      $Result = $CORS->process($Request, $Response, $passthrough);

      yield new Assertion(description: 'CORS exposes configured Fallback property')
         ->expect($CORS->Fallback)
         ->to->be($Fallback)
         ->assert();

      yield new Assertion(description: 'CORS Fallback sees primed 403, Vary: Origin only, and zero ACAO headers')
         ->expect($seen)
         ->to->be([
            'code' => 403,
            'vary' => 'Origin',
            'acao' => null,
         ])
         ->assert();

      yield new Assertion(description: 'CORS Fallback overrides Accept: application/json and stays normalized to 403')
         ->expect(
            $Result->code === 403
            && $Result->Header->get('Content-Type') === 'application/json'
            && $Result->Body->raw === '{"error":"origin_blocked"}'
            && $Result->Header->get('Vary') === 'Origin'
         )
         ->to->be(true)
         ->assert();

      // # 3b: Custom Fallback returning void/null, non-Response object, or fresh Response
      [$Request, $Response] = $createMocks(requestHeaders: [
         'Origin' => 'https://evil.example.com',
         'Accept' => 'application/json',
      ]);
      $VoidCORS = new CORS(
         origins: ['https://app.example.com'],
         Fallback: static function (object $Request, object $Response): void {
            $Response(code: 200, body: 'void_fallback');
         }
      );
      $VoidResult = $VoidCORS->process($Request, $Response, $passthrough);

      yield new Assertion(description: 'CORS Fallback returning void normalizes original Response to 403')
         ->expect(
            $VoidResult === $Response
            && $VoidResult->code === 403
            && $VoidResult->Body->raw === 'void_fallback'
            && $VoidResult->Header->get('Vary') === 'Origin'
         )
         ->to->be(true)
         ->assert();

      [$Request, $Response] = $createMocks(requestHeaders: [
         'Origin' => 'https://evil.example.com',
         'Accept' => 'application/json',
      ]);
      $BogusCORS = new CORS(
         origins: ['https://app.example.com'],
         Fallback: static function (object $Request, object $Response): object {
            $Response(code: 200, body: 'non_response_return');

            return new stdClass;
         }
      );
      $BogusResult = $BogusCORS->process($Request, $Response, $passthrough);

      yield new Assertion(description: 'CORS Fallback returning a non-Response object still normalizes original Response to 403')
         ->expect(
            $BogusResult === $Response
            && $BogusResult->code === 403
            && $BogusResult->Body->raw === 'non_response_return'
         )
         ->to->be(true)
         ->assert();

      [$Request, $Response] = $createMocks(requestHeaders: [
         'Origin' => 'https://evil.example.com',
         'Accept' => 'application/json',
      ]);
      $FreshResponse = new Response(code: 200, headers: ['Content-Type' => 'application/json'], body: '{"fresh":true}');
      $FreshCORS = new CORS(
         origins: ['https://app.example.com'],
         Fallback: static fn (): Response => $FreshResponse
      );
      $FreshResult = $FreshCORS->process($Request, $Response, $passthrough);

      yield new Assertion(description: 'CORS Fallback returning a fresh Response keeps 403 and preserves Vary: Origin')
         ->expect(
            $FreshResult === $FreshResponse
            && $FreshResult->code === 403
            && $FreshResult->Header->get('Vary') === 'Origin'
         )
         ->to->be(true)
         ->assert();

      // # 4: Custom Fallback throwing — propagates cleanly with Vary: Origin intact (e.g. for Web\API\Problems)
      $thrown = false;
      [$Request, $Response] = $createMocks(requestHeaders: [
         'Origin' => 'https://evil.example.com',
         'Accept' => 'application/json',
      ]);
      $CORS = new CORS(
         origins: ['https://app.example.com'],
         Fallback: static function (object $Request, object $Response): never {
            throw new RuntimeException('origin refused');
         }
      );
      try {
         $CORS->process($Request, $Response, $passthrough);
      }
      catch (RuntimeException $Exception) {
         $thrown = ($Exception->getMessage() === 'origin refused');
      }

      yield new Assertion(description: 'CORS Fallback exception propagates cleanly while keeping Vary: Origin and no ACAO')
         ->expect(
            $thrown === true
            && $Response->code === 403
            && $Response->Header->get('Vary') === 'Origin'
            && $Response->Header->get('Access-Control-Allow-Origin') === null
         )
         ->to->be(true)
         ->assert();
   })
);
