<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use const Bootgly\WPI;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * The site root is decided from the normalized path, not the raw target:
 * `/?a=1`, `/?` and `//` reach the root route like `/` does, and the Route's
 * `path` reads `'/'` for every spelling of the root.
 */
return new Test(
   description: 'Router: every spelling of the root (query string, empty query, extra slashes) reaches the root route',
   test: new Assertions(Case: function (): Generator {
      // ! A warm Router per table: one with root routes, one with only a catch-all.
      $Warm = static function (Router $Router): Router {
         new ReflectionClass(Router::class)->getMethod('flatten')->invoke($Router);
         $Router->cached = true;

         return $Router;
      };

      $Router = new Router;
      $Router->serve('/', 'root-body', 'GET');
      $Router->route('/', static function (Request $Request, Response $Response): Response {
         return $Response(body: 'root-closure');
      }, 'POST');
      $Router->serve('/plain', 'plain', 'GET');
      $Router->serve('/dynamic/:id', 'dynamic', 'GET');
      $Warm($Router);

      $CatchAll = new Router;
      $CatchAll->serve('/plain', 'plain', 'GET');
      $CatchAll->route('/*', static function (Request $Request, Response $Response): Response {
         return $Response(code: 404, body: 'catch-all');
      }, 'GET');
      $Warm($CatchAll);

      $WPI = WPI;
      $OldRequest = $WPI->Request ?? null;
      $OldResponse = $WPI->Response ?? null;
      $Request = new Request;
      $Request->protocol = 'HTTP/1.1';
      $URIProperty = new ReflectionProperty(Request::class, 'URI');
      $URLProperty = new ReflectionProperty(Request::class, '_URL');
      $WPI->Request = $Request;

      /**
       * @return array{0:Response|false|null,1:Response,2:string}
       */
      $Resolve = static function (
         Router $Router,
         string $URI,
         string $method = 'GET'
      ) use ($Request, $URIProperty, $URLProperty, $WPI): array {
         $Request->method = $method;
         $URIProperty->setValue($Request, $URI);
         $URLProperty->setValue($Request, null);
         $Response = new Response;
         $WPI->Response = $Response;

         $Result = $Router->resolve();

         return [$Result, $Response, $Router->Route->path];
      };

      try {
         // @ The bare root is the control: its answer is what every spelling must give.
         $roots = [];
         foreach (['/', '/?a=1', '/?', '//', '///?utm_source=x'] as $URI) {
            [$Result, $Response, $path] = $Resolve($Router, $URI);
            $roots[$URI] = $Result === $Response
               && $Response->Body->raw === 'root-body'
               && $path === '/';
         }

         yield new Assertion(description: 'GET of /, /?a=1, /?, // and ///?… all serve the root body with path "/"')
            ->expect($roots)
            ->to->be([
               '/' => true,
               '/?a=1' => true,
               '/?' => true,
               '//' => true,
               '///?utm_source=x' => true,
            ])
            ->assert();

         [$ClosureResult, $ClosureResponse, $closurePath] = $Resolve($Router, '/?a=1', 'POST');
         yield new Assertion(description: 'a closure root route answers its method with a query string')
            ->expect(
               $ClosureResult === $ClosureResponse
               && $ClosureResponse->Body->raw === 'root-closure'
               && $closurePath === '/'
            )
            ->to->be(true)
            ->assert();

         // @ Controls: non-root paths with a query string, and a miss, are unchanged.
         [$PlainResult, $PlainResponse, $plainPath] = $Resolve($Router, '/plain?a=1');
         [$DynamicResult, $DynamicResponse, $dynamicPath] = $Resolve($Router, '/dynamic/7?a=1');
         $dynamicID = $Router->Route->Params->id;
         [$Miss, , $missPath] = $Resolve($Router, '/nope?a=1');
         [$MethodMiss] = $Resolve($Router, '/?a=1', 'PUT');
         yield new Assertion(description: 'non-root paths with a query string and misses keep their behavior')
            ->expect(
               $PlainResult === $PlainResponse
               && $PlainResponse->Body->raw === 'plain'
               && $plainPath === '/plain'
               && $DynamicResult === $DynamicResponse
               && $DynamicResponse->Body->raw === 'dynamic'
               && $dynamicPath === '/dynamic/7'
               && $dynamicID === '7'
               && $Miss === null
               && $missPath === '/nope'
               && $MethodMiss === null
            )
            ->to->be(true)
            ->assert();

         // @ No root route: every spelling of the root falls to the catch-all, path "/".
         $catches = [];
         foreach (['/', '/?q=1', '//'] as $URI) {
            [$Result, $Response, $path] = $Resolve($CatchAll, $URI);
            $catches[$URI] = $Result instanceof Response
               && $Response->code === 404
               && $Response->Body->raw === 'catch-all'
               && $path === '/';
         }
         yield new Assertion(description: 'without a root route, every root spelling reaches the catch-all with path "/"')
            ->expect($catches)
            ->to->be(['/' => true, '/?q=1' => true, '//' => true])
            ->assert();
      }
      finally {
         if ($OldRequest instanceof Request) {
            $WPI->Request = $OldRequest;
         }
         else {
            unset($WPI->Request);
         }

         if ($OldResponse instanceof Response) {
            $WPI->Response = $OldResponse;
         }
         else {
            unset($WPI->Response);
         }
      }
   })
);
