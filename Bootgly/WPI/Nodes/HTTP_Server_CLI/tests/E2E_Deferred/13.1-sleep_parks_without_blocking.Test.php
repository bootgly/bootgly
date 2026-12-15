<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Events\Delay;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Timeout;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Deferred\Routes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Idle\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * `Response::sleep()` parks deferred work on a monotonic one-shot timer:
 *
 * - the answer never comes before the pause, and comes close after it;
 * - the worker keeps serving other connections while work sleeps, and
 *   concurrent sleepers wake in deadline order, not in arrival order;
 * - fifty concurrent sleepers end together, not one after another;
 * - the deferral budget interrupts a sleep (`Response\Timeout`: 503, or
 *   the work's own catch), and a client that leaves ends the sleeping work
 *   through its `finally`;
 * - `sleep(0)` and a `sleep()` outside deferred work — inline, or in a Fiber
 *   `defer()` did not create — return at once, without yielding the worker;
 * - a bad duration, in or out of deferred work, and a `Delay` handed to
 *   `wait()` are refused.
 */
$Probe = new class {
   /** @var array<string,mixed> */
   public array $single = [];
   /** @var array<string,mixed> */
   public array $ping = [];
   /** @var array<string,mixed> */
   public array $long = [];
   /** @var array<string,mixed> */
   public array $short = [];
   public float $longAt = 0.0;
   public float $shortAt = 0.0;
   /** @var array<int,int> */
   public array $fleet = [];
   public float $fleetAt = 0.0;
   /** @var array<string,mixed> */
   public array $budget = [];
   /** @var array<string,mixed> */
   public array $caught = [];
   /** @var array<string,mixed> */
   public array $left = [];
   /** @var array<string,mixed> */
   public array $zero = [];
   /** @var array<string,mixed> */
   public array $inline = [];
   /** @var array<string,mixed> */
   public array $zeroOrder = [];
   /** @var array<string,mixed> */
   public array $fiber = [];
   /** @var array<string,mixed> */
   public array $inlineInvalid = [];
   /** @var array<string,mixed> */
   public array $invalid = [];
   /** @var array<string,mixed> */
   public array $delay = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      try {
         // @ One pause, alone
         $Socket = Client::open($hostPort);
         $Probe->single = Client::send($Socket, Client::request('/sleep/300', $testIndex), 4.0);
         Client::close($Socket);

         // @ Two sleepers in flight, the longer first; a third connection is
         //   answered while both sleep
         $Long = Client::open($hostPort);
         $Short = Client::open($hostPort);
         $started = microtime(true);
         fwrite($Long, Client::request('/sleep/600', $testIndex));
         fwrite($Short, Client::request('/sleep/300', $testIndex));
         $Socket = Client::open($hostPort);
         $Probe->ping = Client::send($Socket, Client::request('/sleep/ping', $testIndex), 4.0);
         Client::close($Socket);
         $Probe->short = Client::send($Short, '', 4.0);
         $Probe->shortAt = microtime(true) - $started;
         $Probe->long = Client::send($Long, '', 4.0);
         $Probe->longAt = microtime(true) - $started;
         Client::close($Short);
         Client::close($Long);

         // @ Fifty sleepers at once
         $Fleet = [];
         for ($i = 0; $i < 50; $i++) {
            $Fleet[$i] = Client::open($hostPort);
         }
         $started = microtime(true);
         foreach ($Fleet as $Member) {
            fwrite($Member, Client::request('/sleep/300', $testIndex));
         }
         foreach ($Fleet as $i => $Member) {
            $answer = Client::send($Member, '', 4.0);
            $Probe->fleet[$i] = $answer['code'];
            Client::close($Member);
         }
         $Probe->fleetAt = microtime(true) - $started;

         // @ The budget interrupts a sleep — unhandled, then caught
         $Socket = Client::open($hostPort);
         $Probe->budget = Client::send($Socket, Client::request('/sleep/budget', $testIndex), 4.0);
         Client::close($Socket);
         $Socket = Client::open($hostPort);
         $Probe->caught = Client::send($Socket, Client::request('/sleep/caught', $testIndex), 4.0);
         Client::close($Socket);

         // @ A client that leaves mid-sleep: the work ends through its finally
         $Socket = Client::open($hostPort);
         fwrite($Socket, Client::request('/sleep/leave', $testIndex));
         usleep(150_000);
         Client::close($Socket);
         usleep(150_000);
         $Socket = Client::open($hostPort);
         $Probe->left = Client::send($Socket, Client::request('/sleep/left', $testIndex), 4.0);
         Client::close($Socket);

         // @ Nothing to wait for
         $Socket = Client::open($hostPort);
         $Probe->zero = Client::send($Socket, Client::request('/sleep/0', $testIndex), 4.0);
         $Probe->inline = Client::send($Socket, Client::request('/sleep/inline', $testIndex), 4.0);
         $Probe->zeroOrder = Client::send($Socket, Client::request('/sleep/zero-order', $testIndex), 4.0);
         $Probe->fiber = Client::send($Socket, Client::request('/sleep/fiber', $testIndex), 4.0);
         Client::close($Socket);

         // @ Refused
         $Socket = Client::open($hostPort);
         $Probe->invalid = Client::send($Socket, Client::request('/sleep/invalid', $testIndex), 4.0);
         Client::close($Socket);
         $Socket = Client::open($hostPort);
         $Probe->inlineInvalid = Client::send($Socket, Client::request('/sleep/inline-invalid', $testIndex), 4.0);
         Client::close($Socket);
         $Socket = Client::open($hostPort);
         $Probe->delay = Client::send($Socket, Client::request('/sleep/wait-delay', $testIndex), 4.0);
         Client::close($Socket);
      }
      catch (Throwable $Throwable) {
         $Probe->error = $Throwable::class . ': ' . $Throwable->getMessage();
      }

      return "GET /deferred/ping HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router): Generator {
      $pause = static function (int $milliseconds): Closure {
         return static function (Request $Request, Response $Response) use ($milliseconds) {
            return $Response->defer(static function (Response $Response) use ($milliseconds): void {
               $started = hrtime(true);
               $Response->sleep($milliseconds / 1000);
               $Response->JSON->send([
                  'slept' => $milliseconds,
                  'elapsed' => (hrtime(true) - $started) / 1_000_000_000,
               ]);
            });
         };
      };
      yield $Router->route('/sleep/0', $pause(0), GET);
      yield $Router->route('/sleep/300', $pause(300), GET);
      yield $Router->route('/sleep/600', $pause(600), GET);
      yield $Router->route('/sleep/ping', static function (Request $Request, Response $Response) {
         return $Response->JSON->send(['pong' => true]);
      }, GET);
      yield $Router->route('/sleep/budget', static function (Request $Request, Response $Response) {
         return $Response->defer(static function (Response $Response): void {
            $Response->sleep(5);
            $Response->JSON->send(['late' => true]);
         }, timeout: 0.3);
      }, GET);
      yield $Router->route('/sleep/caught', static function (Request $Request, Response $Response) {
         return $Response->defer(static function (Response $Response): void {
            try {
               $Response->sleep(5);
               $Response->JSON->send(['caught' => null]);
            }
            catch (Timeout $Timeout) {
               $Response->JSON->send(['caught' => $Timeout->timeout]);
            }
         }, timeout: 0.3);
      }, GET);
      yield $Router->route('/sleep/leave', static function (Request $Request, Response $Response) {
         return $Response->defer(static function (Response $Response): void {
            try {
               $Response->sleep(2);
               $GLOBALS['BOOTGLY_E2E_SLEEP_LEFT'] = 'resumed';
            }
            finally {
               $GLOBALS['BOOTGLY_E2E_SLEEP_LEFT'] ??= 'finally';
            }
            $Response->JSON->send(['left' => false]);
         });
      }, GET);
      yield $Router->route('/sleep/left', static function (Request $Request, Response $Response) {
         return $Response->JSON->send(['left' => $GLOBALS['BOOTGLY_E2E_SLEEP_LEFT'] ?? null]);
      }, GET);
      yield $Router->route('/sleep/inline', static function (Request $Request, Response $Response) {
         $started = hrtime(true);
         $Response->sleep(5);

         return $Response->JSON->send(['elapsed' => (hrtime(true) - $started) / 1_000_000_000]);
      }, GET);
      yield $Router->route('/sleep/zero-order', static function (Request $Request, Response $Response) {
         return $Response->defer(static function (Response $Response): void {
            $seen = 'before';
            // ! A zero-delay timer fires on the next pass: only a sleep(0) that
            //   parked the work would let it run first
            TCP_Server_CLI::$Event->defer((int) hrtime(true), static function () use (&$seen): void {
               $seen = 'interleaved';
            });
            $Response->sleep(0);
            $Response->JSON->send(['seen' => $seen]);
         });
      }, GET);
      yield $Router->route('/sleep/fiber', static function (Request $Request, Response $Response) {
         // ! A Fiber of the handler's own, not one `defer()` created
         $Fiber = new Fiber(static function () use ($Response): float {
            $started = hrtime(true);
            $Response->sleep(5);

            return (hrtime(true) - $started) / 1_000_000_000;
         });
         $Fiber->start();
         $terminated = $Fiber->isTerminated();

         return $Response->JSON->send([
            'terminated' => $terminated,
            'elapsed' => $terminated ? $Fiber->getReturn() : null,
         ]);
      }, GET);
      yield $Router->route('/sleep/inline-invalid', static function (Request $Request, Response $Response) {
         $Response->sleep(-1);

         return $Response->JSON->send(['slept' => true]);
      }, GET);
      yield $Router->route('/sleep/invalid', static function (Request $Request, Response $Response) {
         return $Response->defer(static function (Response $Response): void {
            $Response->sleep(-1);
            $Response->JSON->send(['slept' => true]);
         });
      }, GET);
      yield $Router->route('/sleep/wait-delay', static function (Request $Request, Response $Response) {
         return $Response->defer(static function (Response $Response): void {
            $Response->wait(new Delay(0.1)); // @phpstan-ignore argument.type
            $Response->JSON->send(['waited' => true]);
         });
      }, GET);
      yield from Routes::mount($Router);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $evidence = json_encode([
         'error' => $Probe->error,
         'single' => $Probe->single,
         'ping' => $Probe->ping,
         'short' => [$Probe->shortAt, $Probe->short],
         'long' => [$Probe->longAt, $Probe->long],
         'fleet' => [$Probe->fleetAt, array_count_values($Probe->fleet)],
         'budget' => $Probe->budget,
         'caught' => $Probe->caught,
         'left' => $Probe->left,
         'zero' => $Probe->zero,
         'inline' => $Probe->inline,
         'zeroOrder' => $Probe->zeroOrder,
         'fiber' => $Probe->fiber,
         'invalid' => $Probe->invalid,
         'inlineInvalid' => $Probe->inlineInvalid,
         'delay' => $Probe->delay,
      ]);
      $decode = static function (array $answer): array {
         $body = json_decode((string) ($answer['body'] ?? ''), true);

         return is_array($body) ? $body : [];
      };

      yield new Assertion(
         description: 'A deferred sleep answers after its pause, never before',
         fallback: "Unexpected single sleep: {$evidence}"
      )
         ->expect([
            $Probe->error,
            $Probe->single['code'] ?? 0,
            $decode($Probe->single)['slept'] ?? null,
            ($decode($Probe->single)['elapsed'] ?? 0.0) >= 0.3,
            ($Probe->single['elapsed'] ?? 0.0) >= 0.3 && ($Probe->single['elapsed'] ?? 9.0) < 1.5,
         ])
         ->to->be(['', 200, 300, true, true])
         ->assert();

      yield new Assertion(
         description: 'The worker answers another connection while work sleeps',
         fallback: "A sleeping deferral blocked the worker: {$evidence}"
      )
         ->expect([$Probe->ping['code'] ?? 0, ($Probe->ping['elapsed'] ?? 9.0) < 0.25])
         ->to->be([200, true])
         ->assert();

      yield new Assertion(
         description: 'Concurrent sleepers wake in deadline order, each near its own pause',
         fallback: "Sleepers did not wake on their own deadlines: {$evidence}"
      )
         ->expect([
            $Probe->short['code'] ?? 0,
            $Probe->long['code'] ?? 0,
            $Probe->shortAt >= 0.3 && $Probe->shortAt < 0.55,
            $Probe->longAt >= 0.6 && $Probe->longAt < 1.5,
         ])
         ->to->be([200, 200, true, true])
         ->assert();

      yield new Assertion(
         description: 'Fifty concurrent sleepers end together, not one after another',
         fallback: "The fleet was serialized or lost answers: {$evidence}"
      )
         ->expect([array_count_values($Probe->fleet), $Probe->fleetAt >= 0.3 && $Probe->fleetAt < 2.0])
         ->to->be([[200 => 50], true])
         ->assert();

      yield new Assertion(
         description: 'The deferral budget interrupts a sleep: 503 when unhandled, the work\'s own answer when caught',
         fallback: "The budget did not reach the sleeping work: {$evidence}"
      )
         ->expect([
            $Probe->budget['code'] ?? 0,
            ($Probe->budget['elapsed'] ?? 9.0) < 1.5,
            $Probe->caught['code'] ?? 0,
            $decode($Probe->caught)['caught'] ?? null,
            ($Probe->caught['elapsed'] ?? 9.0) < 1.5,
         ])
         ->to->be([503, true, 200, 0.3, true])
         ->assert();

      yield new Assertion(
         description: 'A client that leaves mid-sleep ends the work through its finally, never resuming it',
         fallback: "The abandoned sleeper resumed or never unwound: {$evidence}"
      )
         ->expect([$Probe->left['code'] ?? 0, $decode($Probe->left)['left'] ?? null])
         ->to->be([200, 'finally'])
         ->assert();

      yield new Assertion(
         description: 'sleep(0) and a sleep() outside deferred work — inline or in a foreign Fiber — return at once, without yielding',
         fallback: "A zero, inline or foreign-Fiber sleep paused: {$evidence}"
      )
         ->expect([
            $Probe->zero['code'] ?? 0,
            ($Probe->zero['elapsed'] ?? 9.0) < 0.25,
            $Probe->inline['code'] ?? 0,
            ($decode($Probe->inline)['elapsed'] ?? 9.0) < 0.1,
            $decode($Probe->zeroOrder)['seen'] ?? null,
            $decode($Probe->fiber)['terminated'] ?? null,
            ($decode($Probe->fiber)['elapsed'] ?? 9.0) < 0.1,
         ])
         ->to->be([200, true, 200, true, 'before', true, true])
         ->assert();

      yield new Assertion(
         description: 'A negative pause, in or out of deferred work, and a Delay handed to wait() are refused (500)',
         fallback: "A bad pause was accepted: {$evidence}"
      )
         ->expect([$Probe->invalid['code'] ?? 0, $Probe->inlineInvalid['code'] ?? 0, $Probe->delay['code'] ?? 0])
         ->to->be([500, 500, 500])
         ->assert();
   })
);
