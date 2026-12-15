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
use Bootgly\ABI\Data\Language;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Recovering;


/**
 * RES-16, RES-17: a deferral with a budget leaves nothing behind once it is
 * answered — no expiry armed on the reactor and no garbage for the cycle
 * collector — on the success path (the settle observer stops the work's
 * deadline) and on the errored path (the boundary walk's own deadline is
 * stopped too, and holds no cycle) — also when a recovery boundary hands
 * the generation off to a nested deferral, where only the loop's `finally`
 * stops the walk.
 *
 * Driven through the real `defer()` and job loop with the worker reactor
 * installed, over a real connection on a socket pair, the cycle collector
 * disabled while a leg runs.
 */
return new Test(
   description: 'A budgeted deferral leaves no expiry armed and no cyclic garbage, answered or errored',
   test: new Assertions(Case: function (): Generator {
      $WPI = WPI;
      $Parked = new ReflectionProperty(Response::class, 'Pool');
      $Contexts = new ReflectionProperty(Language::class, 'Contexts');

      // ! Statics this case writes — directly, or through defer() and the
      //   job loop
      $OldEvent = isset(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $OldRouter = isset($WPI->Router) ? $WPI->Router : null;
      $OldAmbient = isset($WPI->Request) ? $WPI->Request : null;
      $OldAnswer = isset($WPI->Response) ? $WPI->Response : null;
      $OldPool = $Parked->getValue();
      $OldContexts = $Contexts->getValue();
      $oldTimeout = Response::$deferredTimeout;
      $OldEnvironment = SAPI::$Environment;
      $OldMiddlewares = isset(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldCatcher = Catcher::$Environment;
      $OldReporters = Throwables::$reporters;
      $collectable = gc_enabled();

      $Sockets = [];
      $Select = null;

      // ! A decoded per-connection Request
      $Decode = static function (string $path): Request {
         $Connection = new ReflectionClass(Connection::class)->newInstanceWithoutConstructor();
         $Connection->ip = '127.0.0.1';
         $Connection->port = 40197;
         $Connection->encrypted = false;
         $Connection->writes = 1;
         $Package = new class extends TCPPackages {
            public function __construct () {}

            public function reject (string $raw): void
            {
               throw new RuntimeException("A 1.97 head was rejected: {$raw}");
            }
         };
         $Package->Connection = $Connection;
         $Request = new Request;
         $Request->reset();
         $buffer = "GET {$path} HTTP/1.1\r\nHost: localhost\r\n\r\n";
         $Request->decode($Package, $buffer, strlen($buffer));

         return $Request;
      };
      // ! The worker's Response for one live request on a socket pair
      $respond = static function () use (&$Sockets, $Decode): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('U197 could not open a socket pair.');
         }
         [$Server, $Client] = $Pair;
         stream_set_blocking($Server, false);
         stream_set_blocking($Client, false);
         $Sockets[] = $Server;
         $Sockets[] = $Client;

         $Connection = new Connection($Server, '127.0.0.1', 40197);
         $Response = new Response;
         $Response->reset($Connection, $Decode('/u197'));

         return [$Response, $Connection, $Client];
      };
      // ! Whatever reached the client end, without blocking
      $Receive = static function (mixed $Client): string {
         $wire = '';
         while (is_resource($Client)) {
            $chunk = @fread($Client, 65_536);
            if ($chunk === false || $chunk === '') {
               break;
            }
            $wire .= $chunk;
         }

         return $wire;
      };
      // ! Bounded run: short reactor slices until `$Done` holds
      $run = static function (Select $Select, Closure $Done, float $bound): null|string {
         $deadline = microtime(true) + $bound;

         do {
            $Select->defer(microtime(true) + 0.010, static function () use ($Select): void {
               $Select->loop = false; // @phpstan-ignore-line (property on the Select impl)
            });
            $Select->loop = true; // @phpstan-ignore-line (property on the Select impl)

            try {
               $Select->loop();
            }
            catch (Throwable $Throwable) {
               return "{$Throwable->getMessage()}";
            }
         } while ($Done() === false && microtime(true) < $deadline);

         return null;
      };
      // ! Expiries armed on the reactor's monotonic clock — deadlines only;
      //   the run slices above use the wall-clock bucket
      $Engine = new ReflectionProperty(Select::class, 'Timers');
      $timers = static fn (Select $Select): int => count((fn (): array => $this->MonotonicTimers)->call($Engine->getValue($Select))); // @phpstan-ignore-line

      try {
         $Peers = new class implements Connections {
            public function connect (): bool
            {
               return false;
            }
         };
         $Select = new Select($Peers);
         TCP_Server_CLI::$Event = $Select;
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         $WPI->Router = new Router;
         $WPI->Request = $Decode('/ambient');
         $WPI->Response = new Response;
         $Parked->setValue(null, []);
         Response::$deferredTimeout = 0;
         SAPI::$Environment = Environments::Test;
         Catcher::$Environment = null;
         $reports = [];
         Throwables::$reporters = [
            static function (Throwable $Throwable, array $context) use (&$reports): void {
               $reports[] = $Throwable::class;
            },
         ];

         // ! One generation, parked once on the reactor then answered — or
         //   erroring — under `$timeout`: what it left behind
         $generate = static function (int|float $timeout, bool $throws, bool $handoff = false) use ($Select, $respond, $Decode, $Receive, $run, $timers): array {
            // ! A global recovery boundary that hands the errored generation
            //   off to a nested deferral answering it
            SAPI::$Middlewares = new Middlewares;
            if ($handoff) {
               SAPI::$Middlewares->pipe(new class implements Recovering {
                  public function process (object $Request, object $Response, Closure $Next): object
                  {
                     return $Next($Request, $Response);
                  }

                  public function recover (Request $Request, Response $Response, Throwable $Throwable): null|Response
                  {
                     return $Response->defer(static function (Response $Child): void {
                        $Child->JSON->send(['leg' => 'handed off']);
                     });
                  }
               });
            }
            gc_collect_cycles();
            gc_disable();
            [$Response, $Connection, $Client] = $respond();
            $baseline = $timers($Select);
            $log = [];
            $Token = null;

            $Response->defer(static function (Response $Deferred) use (&$log, &$Token, $throws): void {
               $Fiber = Fiber::getCurrent();
               $Generation = $Fiber === null ? null : Cancellation::fetch($Fiber);
               $Token = $Generation === null ? null : WeakReference::create($Generation);
               unset($Fiber, $Generation);

               $Deferred->wait();
               $log[] = 'resumed';

               if ($throws) {
                  throw new RuntimeException('U197 errored work');
               }
               $Deferred->JSON->send(['leg' => 'answered']);
            }, timeout: $timeout);
            $armed = $timers($Select) - $baseline;
            // ! Capture $log by reference: an arrow function captures by value
            //   at creation time ([]), which spun every leg to the full 2 s bound.
            $escaped = $run($Select, static function () use (&$log): bool {
               return $log !== [];
            }, 2.0);
            $wire = '';
            $run($Select, static function () use (&$wire, $Receive, $Client, $handoff): bool {
               $wire .= $Receive($Client);

               return $handoff === false || str_contains($wire, '{"leg":"handed off"}');
            }, $handoff ? 2.0 : 0.0);
            $Response->reset($Connection, $Decode('/next'));
            $wire .= $Receive($Client);
            $observed = [
               'armed' => $armed,
               'escaped' => $escaped,
               'answered' => match (true) {
                  $handoff => str_contains($wire, '{"leg":"handed off"}'),
                  $throws => str_starts_with($wire, 'HTTP/1.1 500'),
                  default => str_contains($wire, '{"leg":"answered"}'),
               },
               'left' => $timers($Select) - $baseline,
               'token' => $Token?->get() !== null,
            ];
            unset($Response, $Connection, $Client, $Token);
            $observed['garbage'] = gc_collect_cycles();
            gc_enable();
            SAPI::$Middlewares = new Middlewares;

            return $observed;
         };

         // @@ A) Answered after the reactor resumed it: the same generation
         //   without a budget is the control of what the harness leaves
         $Control = $generate(0, false);
         $Budgeted = $generate(5, false);
         $evidence = json_encode(['control' => $Control, 'budgeted' => $Budgeted]);

         yield assert(
            assertion: [$Control['armed'], $Control['answered'], $Control['escaped']] === [0, true, null]
               && $Budgeted === ['armed' => 1, 'escaped' => null, 'answered' => true, 'left' => 0, 'token' => false, 'garbage' => $Control['garbage']],
            description: "an answered deferral with a budget stops its deadline at settle — no expiry left on the reactor, its token freed by refcounting, no more garbage than without a budget — observed: {$evidence}"
         );

         // @@ B) Errored after the reactor resumed it: the boundary walk
         //   arms a deadline of its own under a budget
         $reports = [];
         $Control = $generate(0, true);
         $Budgeted = $generate(5, true);
         $evidence = json_encode(['control' => $Control, 'budgeted' => $Budgeted, 'reports' => $reports]);

         // ! The errored generation's own lifetime (its Throwable's trace) is
         //   the control's: only what the budget adds is compared
         yield assert(
            assertion: [$Control['armed'], $Control['answered'], $Control['escaped']] === [0, true, null]
               && $Budgeted === ['armed' => 1, 'escaped' => null, 'answered' => true, 'left' => 0, 'token' => $Control['token'], 'garbage' => $Control['garbage']],
            description: "an errored deferral with a budget stops the boundary walk's deadline too — no expiry left on the reactor, no more garbage than without a budget — observed: {$evidence}"
         );

         // @@ C) Errored, then handed off by a recovery boundary to a nested
         //   deferral: no answer is chosen here, so only the loop's `finally`
         //   stops the walk's deadline — a missed stop would keep re-arming
         //   it on the reactor, ready to interrupt a later generation
         $Control = $generate(0, true, true);
         $Budgeted = $generate(5, true, true);

         $evidence = json_encode(['control' => $Control, 'budgeted' => $Budgeted]);
         yield assert(
            assertion: [$Control['armed'], $Control['answered'], $Control['escaped'], $Control['left']] === [0, true, null, 0]
               && [$Budgeted['armed'], $Budgeted['escaped'], $Budgeted['answered'], $Budgeted['left']] === [1, null, true, 0],
            description: "an errored deferral a boundary hands off still stops the walk's deadline — no expiry left on the reactor — observed: {$evidence}"
         );
      }
      finally {
         if ($collectable) {
            gc_enable();
         }

         if ($Select !== null) {
            try {
               $Select->destroy();
            }
            catch (Throwable) {
               // Teardown only.
            }
         }
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               fclose($Socket);
            }
         }

         $Parked->setValue(null, $OldPool);
         $Contexts->setValue(null, $OldContexts);
         Response::$deferredTimeout = $oldTimeout;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         foreach (['Router' => $OldRouter, 'Request' => $OldAmbient, 'Response' => $OldAnswer] as $slot => $Previous) {
            if ($Previous !== null) {
               $WPI->{$slot} = $Previous;
            }
            else {
               unset($WPI->{$slot});
            }
         }
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         SAPI::$Environment = $OldEnvironment;
         // ! Always: a leg that threw must not leave its handoff boundary piped
         SAPI::$Middlewares = $OldMiddlewares ?? new Middlewares;
         Catcher::$Environment = $OldCatcher;
         Throwables::$reporters = $OldReporters;

         gc_collect_cycles();
      }
   })
);
