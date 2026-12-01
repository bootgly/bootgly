<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;


use function gc_collect_cycles;
use function get_debug_type;
use function sort;
use Closure;
use Generator;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;
use Throwable;
use WeakReference;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


/**
 * `Exchange::finish()` takes the final status code — or, as in 1.3, the final
 * Response, positional or named `Response:` — and records that status for the
 * observers present and late; a Response handed over is read, never kept.
 * `null` still denotes a cancellation, and only the first call finishes.
 */
return new Test(
   description: 'Exchange: finish() takes the 1.3 Response forms and the status code alike, never keeping the Response',
   test: new Assertions(Case: function (): Generator {
      // ! One exchange finished by one form: what its observers saw, whether
      //   the Response it was offered outlived the caller's reference
      $Finish = static function (Closure $Call): array {
         $Exchange = new Exchange;
         $codes = [];
         $Exchange->observe(static function (Exchange $Observed, null|int $code) use (&$codes): void {
            $codes[] = $code;
         });
         $Response = new Response()->code(201);
         $Weak = WeakReference::create($Response);
         try {
            $finished = $Call($Exchange, $Response);
         }
         catch (Throwable $Throwable) {
            $finished = get_debug_type($Throwable);
         }
         unset($Response);
         gc_collect_cycles();
         // @ A late observer replays the terminal status
         $Exchange->observe(static function (Exchange $Observed, null|int $code) use (&$codes): void {
            $codes[] = $code;
         });

         return [
            'finished' => $finished,
            'codes' => $codes,
            'kept' => $Weak->get() !== null,
            'again' => $Exchange->finish(500),
         ];
      };

      yield new Assertion(
         description: 'the 1.3 positional form: finish($Response) records its code, keeps no Response',
      )
         ->expect($Finish(static fn (Exchange $Exchange, Response $Response): bool => $Exchange->finish($Response)))
         ->to->be(['finished' => true, 'codes' => [201, 201], 'kept' => false, 'again' => false])
         ->assert();

      yield new Assertion(
         description: 'the 1.3 named form: finish(Response: $Response) records its code, keeps no Response',
      )
         ->expect($Finish(static fn (Exchange $Exchange, Response $Response): bool => $Exchange->finish(Response: $Response)))
         ->to->be(['finished' => true, 'codes' => [201, 201], 'kept' => false, 'again' => false])
         ->assert();

      yield new Assertion(
         description: 'the status code form: finish(204) records 204',
      )
         ->expect($Finish(static fn (Exchange $Exchange, Response $Response): bool => $Exchange->finish(204)))
         ->to->be(['finished' => true, 'codes' => [204, 204], 'kept' => false, 'again' => false])
         ->assert();

      yield new Assertion(
         description: 'a cancellation: finish(null) records no status',
      )
         ->expect($Finish(static fn (Exchange $Exchange, Response $Response): bool => $Exchange->finish(null)))
         ->to->be(['finished' => true, 'codes' => [null, null], 'kept' => false, 'again' => false])
         ->assert();

      // @ The parameter keeps its 1.3 name and takes every form
      $Parameter = new ReflectionMethod(Exchange::class, 'finish')->getParameters()[0];
      $Type = $Parameter->getType();
      $types = [];
      foreach ($Type instanceof ReflectionUnionType ? $Type->getTypes() : [$Type] as $Member) {
         $types[] = $Member instanceof ReflectionNamedType ? $Member->getName() : '?';
      }
      sort($types);

      yield new Assertion(
         description: 'finish() declares null|int|Response $Response',
      )
         ->expect([$Parameter->getName(), $types])
         ->to->be(['Response', [Response::class, 'int', 'null']])
         ->assert();
   }),
);
