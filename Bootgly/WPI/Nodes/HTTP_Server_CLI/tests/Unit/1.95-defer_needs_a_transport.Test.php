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


/**
 * RES-14: `defer()` on a Response bound to no request — one the application
 * built itself — fails loudly with a `LogicException` instead of dropping the
 * work; the work never runs. The detached stand-in a resource kept past its
 * job answers for (deferred from birth) still defers nothing, silently.
 */
return new Test(
   description: 'Response: defer() without a transport throws, and the detached stand-in still defers nothing',
   test: new Assertions(Case: function (): Generator {
      // @ A Response the application built itself
      $Response = new Response;
      $ran = false;
      $thrown = null;
      try {
         $Response->defer(static function () use (&$ran): void {
            $ran = true;
         });
      }
      catch (LogicException $LogicException) {
         $thrown = $LogicException->getMessage();
      }

      yield new Assertion(
         description: 'defer() on a Response with no transport throws LogicException and runs nothing — ' . json_encode([$thrown, $ran])
      )
         ->expect([is_string($thrown) && str_contains($thrown, 'bound to a request'), $ran, $Response->deferred])
         ->to->be([true, false, false])
         ->assert();

      // @ The detached stand-in (deferred from birth, no transport)
      $Substitute = Closure::bind(static fn (): Response => Response::substitute(), null, Response::class);
      $Inert = $Substitute();
      $ran = false;
      $returned = null;
      $error = '';
      try {
         $returned = $Inert->defer(static function () use (&$ran): void {
            $ran = true;
         });
      }
      catch (Throwable $Throwable) {
         $error = $Throwable::class;
      }

      yield new Assertion(
         description: 'defer() on the detached stand-in returns it and runs nothing — ' . json_encode([$error, $ran])
      )
         ->expect([$returned === $Inert, $ran, $error, $Inert->deferred])
         ->to->be([true, false, '', true])
         ->assert();
   })
);
