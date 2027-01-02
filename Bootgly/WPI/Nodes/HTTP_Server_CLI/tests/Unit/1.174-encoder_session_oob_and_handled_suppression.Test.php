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
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Events as SessionEvents;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handler as SessionHandler;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handling as SessionHandling;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * Pins post-handler out-of-band / deferred suppression invariants across both
 * `Encoder_` and `Encoder_Testing`:
 *
 * - `Session\Events::Destroy` emitting inline out-of-band via a cloned Response
 *   when `$observed === false` (no `Handled` listener) suppresses the sync wire
 *   and never splits the HTTP response;
 * - `Session\Events::Destroy` scheduling a suspended deferral when
 *   `$observed === false` suppresses the sync wire and delivers only the
 *   deferred response once the reactor runs;
 * - `Session\Events::Destroy` emitting inline out-of-band and then throwing
 *   reports the exception under phase `'Session'` without appending a duplicate
 *   500 response;
 * - `Session\Events::Destroy` scheduling a suspended deferral and then throwing
 *   terminates the pending exchange with a single 500 so the cancelled deferral
 *   never emits a second response later;
 * - legacy unbound `$Response->deferred = true` (`$Exchange === null`,
 *   `$observed === false`) keeps returning empty wire;
 * - `RequestEvents::Handled` (`$observed === true`) emitting inline out-of-band
 *   through a cloned Response suppresses the sync wire;
 * - ordinary synchronous requests (`$observed === false`, no session) emit the
 *   normal single `HTTP/1.1 200 OK` response;
 * - `Session\Events::Destroy` emitting inline out-of-band suppresses
 *   `RequestEvents::Handled` dispatch on both encoders;
 * - `Session\Events::Destroy` committing a streaming head (`open()` + `write()`
 *   + `wait()`) and then throwing reports once under `'Session'` and never
 *   injects a `500` response into the open stream.
 */
if (! class_exists('U1174SessionStore', false)) {
   /**
    * Minimal in-memory Session handler that succeeds on destroy() without disk I/O.
    */
   final class U1174SessionStore implements SessionHandling
   {
      public function read (string $sessionId): string|false
      {
         return false;
      }

      public function write (string $sessionId, string $sessionData): bool
      {
         return true;
      }

      public function touch (string $sessionId): bool
      {
         return true;
      }

      public function destroy (string $sessionId): bool
      {
         return true;
      }

      public function purge (int $maxLifetime): bool
      {
         return true;
      }
   }
}


return new Test(
   description: 'Encoder_ and Encoder_Testing suppress sync wire when Session::save() or Handled emits or defers out-of-band',
   test: function () {
      $WPI = WPI;
      $Parked = new ReflectionProperty(Response::class, 'Pool');
      $RequestPool = new ReflectionProperty(Decoder_::class, 'Pool');
      $Contexts = new ReflectionProperty(Language::class, 'Contexts');
      $slots = ['Request', 'Response', 'Router'];

      // ! Whether a WPI slot is bound to its server static
      $Bound = static function (string $slot) use ($WPI): bool {
         if (
            isset($WPI->{$slot}) === false
            || isset(HTTP_Server_CLI::${$slot}) === false
            || $WPI->{$slot} !== HTTP_Server_CLI::${$slot}
         ) {
            return false;
         }

         $Saved = HTTP_Server_CLI::${$slot};
         $Fresh = match ($slot) {
            'Request' => new Request,
            'Response' => new Response,
            default => new Router,
         };
         HTTP_Server_CLI::${$slot} = $Fresh;
         $bound = $WPI->{$slot} === $Fresh;
         HTTP_Server_CLI::${$slot} = $Saved;

         return $bound;
      };

      // ! Snapshot all global statics touched by this spec
      $OldEvent = isset(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $oldContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $OldStatics = [];
      $OldSlots = [];
      $bound = [];
      foreach ($slots as $slot) {
         $bound[$slot] = $Bound($slot);
         $OldStatics[$slot] = isset(HTTP_Server_CLI::${$slot}) ? HTTP_Server_CLI::${$slot} : null;
         $OldSlots[$slot] = isset($WPI->{$slot}) ? $WPI->{$slot} : null;
      }
      $OldHandler = isset(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isset(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldEnvironment = SAPI::$Environment;
      $oldIndex = SAPI::$testIndexHeader;
      $OldCatcher = Catcher::$Environment;
      $OldReporters = Throwables::$reporters;
      $OldEmitter = isset(Emitter::$Instance) ? Emitter::$Instance : null;
      $OldSessionHandler = SessionHandler::$instance;
      $oldSessionSecure = Session::$secure;
      $OldPool = $Parked->getValue();
      $OldContexts = $Contexts->getValue();
      $oldTimeout = Response::$deferredTimeout;
      $OldRequestPool = $RequestPool->getValue();

      $Sockets = [];
      $Select = null;
      $port = 41174;
      $Evidence = ['error' => ''];

      // ! Non-blocking UNIX socket pair for real Decoder_ + Encoder_ I/O
      $Open = static function () use (&$Sockets, &$port): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('U1174 could not open a socket pair.');
         }
         [$Server, $Client] = $Pair;
         stream_set_blocking($Server, false);
         stream_set_blocking($Client, false);
         stream_set_read_buffer($Server, 0);
         $Sockets[] = $Server;
         $Sockets[] = $Client;

         return [new Connection($Server, '127.0.0.1', ++$port), $Server, $Client];
      };
      // ! Drain all currently available bytes from the client end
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
      // ! Run bounded reactor slices until `$Done` holds or `$bound` elapses
      $Run = static function (Select $Select, Closure $Done, float $bound): null|string {
         $deadline = microtime(true) + $bound;

         do {
            $Select->defer(microtime(true) + 0.010, static function () use ($Select): void {
               $Select->loop = false;
            });
            $Select->loop = true;

            try {
               $Select->loop();
            }
            catch (Throwable $Throwable) {
               return $Throwable->getMessage();
            }
         } while ($Done() === false && microtime(true) < $deadline);

         return null;
      };
      $Status = static fn (string $wire): string => (string) strstr($wire, "\r\n", true);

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
         TCP_Server_CLI::$Decoder = new Decoder_;
         $RequestPool->setValue(null, null);
         $Parked->setValue(null, []);
         Response::$deferredTimeout = 0;
         SAPI::$Environment = Environments::Test;
         SAPI::$testIndexHeader = null;
         Catcher::$Environment = null;
         SessionHandler::$instance = new U1174SessionStore;
         Session::$secure = false;

         $Reports = [];
         Throwables::$reporters = [static function (Throwable $Throwable, array $context) use (&$Reports): void {
            $Reports[] = [$Throwable->getMessage(), $context['phase'] ?? null];
         }];

         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Response = new Response;
         HTTP_Server_CLI::$Router = new Router;
         $WPI->Request = &HTTP_Server_CLI::$Request;
         $WPI->Response = &HTTP_Server_CLI::$Response;
         $WPI->Router = &HTTP_Server_CLI::$Router;
         $Persistent = HTTP_Server_CLI::$Response;

         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = static function (Request $Request, Response $Response): object {
            return match ($Request->URI) {
               '/session-destroy' => (static function () use ($Request, $Response): Response {
                  $Request->Session->set('k', 'v');
                  $Request->Session->delete('k');

                  return $Response(code: 200, body: 'sync-body');
               })(),
               '/unbound-deferred' => (static function () use ($Response): Response {
                  $Response->deferred = true;
                  $Response->Body->raw = 'suppressed-body';

                  return $Response;
               })(),
               '/handled-oob' => $Response(code: 200, body: 'sync-handled'),
               default => $Response(code: 200, body: 'plain-ok'),
            };
         };

         $rows = [];
         foreach ([Encoder_::class, Encoder_Testing::class] as $class) {
            TCP_Server_CLI::$Encoder = new $class;
            $short = substr($class, strrpos($class, '\\') + 1);
            Cache::flush();

            // # 1. Session::Destroy inline out-of-band emission ($observed === false)
            $Emitter = new Emitter;
            $Emitter->listen(SessionEvents::Destroy, static function (Emission $Emission): void {
               $Clone = clone HTTP_Server_CLI::$Response;
               $Clone->defer(static function (Response $Deferred): void {
                  $Deferred(code: 202, body: 'oob-destroy');
               });
            });
            Emitter::$Instance = $Emitter;
            HTTP_Server_CLI::$Response = $Persistent;
            [$Connection, $Server, $Client] = $Open();
            fwrite($Client, "GET /session-destroy HTTP/1.1\r\nHost: localhost\r\n\r\n");
            $Connection->reading($Server);
            $wire = $Receive($Client);
            $rows["{$short} session-inline"] = [
               'responses' => substr_count($wire, 'HTTP/1.1 '),
               'status' => $Status($wire),
               'hasOob' => str_contains($wire, 'oob-destroy'),
               'hasSync' => str_contains($wire, 'sync-body'),
            ];

            // # 2. Session::Destroy suspended deferral ($observed === false)
            $Emitter = new Emitter;
            $Emitter->listen(SessionEvents::Destroy, static function (Emission $Emission): void {
               $Clone = clone HTTP_Server_CLI::$Response;
               $Clone->defer(static function (Response $Deferred): void {
                  $Deferred->wait();
                  $Deferred(code: 202, body: 'oob-later');
               });
            });
            Emitter::$Instance = $Emitter;
            HTTP_Server_CLI::$Response = $Persistent;
            [$Connection, $Server, $Client] = $Open();
            fwrite($Client, "GET /session-destroy HTTP/1.1\r\nHost: localhost\r\n\r\n");
            $Connection->reading($Server);
            $immediate = $Receive($Client);
            $later = '';
            $escaped = $Run($Select, static function () use ($Receive, $Client, &$later): bool {
               $later .= $Receive($Client);

               return str_contains($later, 'oob-later');
            }, 0.50);
            $rows["{$short} session-suspended"] = [
               'immediate' => $immediate,
               'escaped' => $escaped,
               'responses' => substr_count($later, 'HTTP/1.1 '),
               'status' => $Status($later),
               'hasOob' => str_contains($later, 'oob-later'),
               'hasSync' => str_contains($later, 'sync-body'),
            ];

            // # 3. Session::Destroy emits inline out-of-band AND throws ($observed === false)
            $Reports = [];
            $Emitter = new Emitter;
            $Emitter->listen(SessionEvents::Destroy, static function (Emission $Emission): void {
               $Clone = clone HTTP_Server_CLI::$Response;
               $Clone->defer(static function (Response $Deferred): void {
                  $Deferred(code: 202, body: 'oob-before-throw');
               });

               throw new RuntimeException('u1174-destroy-boom');
            });
            Emitter::$Instance = $Emitter;
            HTTP_Server_CLI::$Response = $Persistent;
            [$Connection, $Server, $Client] = $Open();
            fwrite($Client, "GET /session-destroy HTTP/1.1\r\nHost: localhost\r\n\r\n");
            $Connection->reading($Server);
            $wire = $Receive($Client);
            $rows["{$short} session-inline-throw"] = [
               'responses' => substr_count($wire, 'HTTP/1.1 '),
               'status' => $Status($wire),
               'hasOob' => str_contains($wire, 'oob-before-throw'),
               'has500' => str_contains($wire, 'HTTP/1.1 500'),
               'hasSync' => str_contains($wire, 'sync-body'),
               'reports' => $Reports,
            ];

            // # 4. Session::Destroy schedules suspended deferral AND throws ($observed === false)
            $Reports = [];
            $Emitter = new Emitter;
            $Emitter->listen(SessionEvents::Destroy, static function (Emission $Emission): void {
               $Clone = clone HTTP_Server_CLI::$Response;
               $Clone->defer(static function (Response $Deferred): void {
                  $Deferred->wait();
                  $Deferred(code: 202, body: 'stale-cancelled');
               });

               throw new RuntimeException('u1174-suspended-boom');
            });
            Emitter::$Instance = $Emitter;
            HTTP_Server_CLI::$Response = $Persistent;
            [$Connection, $Server, $Client] = $Open();
            fwrite($Client, "GET /session-destroy HTTP/1.1\r\nHost: localhost\r\n\r\n");
            $Connection->reading($Server);
            $wire = $Receive($Client);
            $after = '';
            $escaped = $Run($Select, static function () use ($Receive, $Client, &$after): bool {
               $after .= $Receive($Client);

               return $after !== '';
            }, 0.05);
            $rows["{$short} session-suspended-throw"] = [
               'responses' => substr_count($wire, 'HTTP/1.1 '),
               'status' => $Status($wire),
               'after' => $after,
               'escaped' => $escaped,
            ];

            // # 5. Legacy unbound $Response->deferred = true ($Exchange === null, $observed === false)
            Emitter::$Instance = new Emitter;
            HTTP_Server_CLI::$Response = $Persistent;
            [$Connection, $Server, $Client] = $Open();
            fwrite($Client, "GET /unbound-deferred HTTP/1.1\r\nHost: localhost\r\n\r\n");
            $Connection->reading($Server);
            $wire = $Receive($Client);
            $rows["{$short} unbound-deferred"] = $wire;

            // # 6. Handled event inline out-of-band emission ($observed === true)
            $Emitter = new Emitter;
            $Emitter->listen(RequestEvents::Handled, static function (Emission $Emission): void {
               [, $Res] = $Emission->payload;
               if ($Res instanceof Response) {
                  $Clone = clone $Res;
                  $Clone->defer(static function (Response $Deferred): void {
                     $Deferred(code: 201, body: 'oob-handled');
                  });
               }
            });
            Emitter::$Instance = $Emitter;
            HTTP_Server_CLI::$Response = $Persistent;
            [$Connection, $Server, $Client] = $Open();
            fwrite($Client, "GET /handled-oob HTTP/1.1\r\nHost: localhost\r\n\r\n");
            $Connection->reading($Server);
            $wire = $Receive($Client);
            $rows["{$short} handled-oob"] = [
               'responses' => substr_count($wire, 'HTTP/1.1 '),
               'status' => $Status($wire),
               'hasOob' => str_contains($wire, 'oob-handled'),
               'hasSync' => str_contains($wire, 'sync-handled'),
            ];

            // # 7. Control: ordinary synchronous request ($observed === false, no session)
            Emitter::$Instance = new Emitter;
            HTTP_Server_CLI::$Response = $Persistent;
            [$Connection, $Server, $Client] = $Open();
            fwrite($Client, "GET /plain HTTP/1.1\r\nHost: localhost\r\n\r\n");
            $Connection->reading($Server);
            $wire = $Receive($Client);
            $rows["{$short} sync-plain"] = [
               'responses' => substr_count($wire, 'HTTP/1.1 '),
               'status' => $Status($wire),
               'endsPlain' => str_ends_with($wire, 'plain-ok'),
            ];

            // # 8. Session::Destroy inline out-of-band emission skips Handled (pins Encoder_Testing post-save resolve)
            $handledCount = 0;
            $Emitter = new Emitter;
            $Emitter->listen(SessionEvents::Destroy, static function (Emission $Emission): void {
               $Clone = clone HTTP_Server_CLI::$Response;
               $Clone->defer(static function (Response $Deferred): void {
                  $Deferred(code: 202, body: 'oob-skip-handled');
               });
            });
            $Emitter->listen(RequestEvents::Handled, static function (Emission $Emission) use (&$handledCount): void {
               $handledCount++;
            });
            Emitter::$Instance = $Emitter;
            HTTP_Server_CLI::$Response = $Persistent;
            [$Connection, $Server, $Client] = $Open();
            fwrite($Client, "GET /session-destroy HTTP/1.1\r\nHost: localhost\r\n\r\n");
            $Connection->reading($Server);
            $wire = $Receive($Client);
            $rows["{$short} session-skips-handled"] = [
               'responses' => substr_count($wire, 'HTTP/1.1 '),
               'status' => $Status($wire),
               'hasOob' => str_contains($wire, 'oob-skip-handled'),
               'hasSync' => str_contains($wire, 'sync-body'),
               'handledCount' => $handledCount,
            ];

            // # 9. Session::Destroy commits streaming head via open() + wait() then throws (R2-F1)
            $Reports = [];
            $Emitter = new Emitter;
            $Emitter->listen(SessionEvents::Destroy, static function (Emission $Emission): void {
               $Clone = clone HTTP_Server_CLI::$Response;
               $Clone->defer(static function (Response $Deferred): void {
                  $Writer = $Deferred->open(200);
                  $Writer->write('chunk-before-throw');
                  $Deferred->wait();
                  $Writer->close();
               });

               throw new RuntimeException('u1174-open-boom');
            });
            Emitter::$Instance = $Emitter;
            HTTP_Server_CLI::$Response = $Persistent;
            [$Connection, $Server, $Client] = $Open();
            fwrite($Client, "GET /session-destroy HTTP/1.1\r\nHost: localhost\r\n\r\n");
            $Connection->reading($Server);
            $wire = $Receive($Client);
            $after = '';
            $escaped = $Run($Select, static function () use ($Receive, $Client, &$after): bool {
               $after .= $Receive($Client);

               return str_contains($after, "0\r\n\r\n");
            }, 0.50);
            $full = "{$wire}{$after}";
            $rows["{$short} session-open-throw"] = [
               'responses' => substr_count($full, 'HTTP/1.1 '),
               'status' => $Status($wire),
               'hasChunk' => str_contains($wire, 'chunk-before-throw'),
               'has500' => str_contains($full, 'HTTP/1.1 500'),
               'hasTerminator' => str_contains($full, "0\r\n\r\n"),
               'escaped' => $escaped,
               'reports' => $Reports,
            ];
         }

         $Evidence['rows'] = $rows;
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = "{$Throwable->getMessage()} @ {$Throwable->getFile()}:{$Throwable->getLine()}";
      }
      finally {
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               @fclose($Socket);
            }
         }

         foreach ($slots as $slot) {
            unset($WPI->{$slot});
            if ($OldStatics[$slot] !== null) {
               HTTP_Server_CLI::${$slot} = $OldStatics[$slot];
            }
            if ($bound[$slot]) {
               $WPI->{$slot} = &HTTP_Server_CLI::${$slot};
            }
            else if ($OldSlots[$slot] !== null) {
               $WPI->{$slot} = $OldSlots[$slot];
            }
         }

         Cache::flush();
         $RequestPool->setValue(null, $OldRequestPool);
         $Parked->setValue(null, $OldPool);
         $Contexts->setValue(null, $OldContexts);
         Response::$deferredTimeout = $oldTimeout;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($OldMiddlewares !== null) {
            SAPI::$Middlewares = $OldMiddlewares;
         }
         SAPI::$Environment = $OldEnvironment;
         SAPI::$testIndexHeader = $oldIndex;
         Catcher::$Environment = $OldCatcher;
         Throwables::$reporters = $OldReporters;
         if ($OldEmitter !== null) {
            Emitter::$Instance = $OldEmitter;
         }
         SessionHandler::$instance = $OldSessionHandler;
         Session::$secure = $oldSessionSecure;

         gc_collect_cycles();
      }

      yield assert(
         assertion: $Evidence['error'] === '',
         description: "the fixture runs without error: {$Evidence['error']}"
      );

      $rows = $Evidence['rows'] ?? [];
      foreach (['Encoder_', 'Encoder_Testing'] as $short) {
         $encoded = (string) json_encode($rows["{$short} session-inline"] ?? null);
         yield assert(
            assertion: ($rows["{$short} session-inline"] ?? null) === [
               'responses' => 1,
               'status' => 'HTTP/1.1 202 Accepted',
               'hasOob' => true,
               'hasSync' => false,
            ],
            description: "{$short}: Session::Destroy inline out-of-band emission suppresses sync wire without response splitting: {$encoded}"
         );

         $encoded = (string) json_encode($rows["{$short} session-suspended"] ?? null);
         yield assert(
            assertion: ($rows["{$short} session-suspended"] ?? null) === [
               'immediate' => '',
               'escaped' => null,
               'responses' => 1,
               'status' => 'HTTP/1.1 202 Accepted',
               'hasOob' => true,
               'hasSync' => false,
            ],
            description: "{$short}: Session::Destroy suspended deferral suppresses sync wire and delivers only deferred wire: {$encoded}"
         );

         $encoded = (string) json_encode($rows["{$short} session-inline-throw"] ?? null);
         yield assert(
            assertion: ($rows["{$short} session-inline-throw"] ?? null) === [
               'responses' => 1,
               'status' => 'HTTP/1.1 202 Accepted',
               'hasOob' => true,
               'has500' => false,
               'hasSync' => false,
               'reports' => [['u1174-destroy-boom', 'Session']],
            ],
            description: "{$short}: Session::Destroy inline out-of-band emission followed by throw reports once and suppresses duplicate 500: {$encoded}"
         );

         $encoded = (string) json_encode($rows["{$short} session-suspended-throw"] ?? null);
         yield assert(
            assertion: ($rows["{$short} session-suspended-throw"] ?? null) === [
               'responses' => 1,
               'status' => 'HTTP/1.1 500 Internal Server Error',
               'after' => '',
               'escaped' => null,
            ],
            description: "{$short}: Session::Destroy suspended deferral followed by throw cancels pending deferral and emits a single 500: {$encoded}"
         );

         $encoded = (string) json_encode($rows["{$short} unbound-deferred"] ?? null);
         yield assert(
            assertion: ($rows["{$short} unbound-deferred"] ?? null) === '',
            description: "{$short}: legacy unbound Response->deferred=true still suppresses sync wire when observed=false: {$encoded}"
         );

         $encoded = (string) json_encode($rows["{$short} handled-oob"] ?? null);
         yield assert(
            assertion: ($rows["{$short} handled-oob"] ?? null) === [
               'responses' => 1,
               'status' => 'HTTP/1.1 201 Created',
               'hasOob' => true,
               'hasSync' => false,
            ],
            description: "{$short}: Handled listener inline out-of-band emission suppresses sync wire when observed=true: {$encoded}"
         );

         $encoded = (string) json_encode($rows["{$short} sync-plain"] ?? null);
         yield assert(
            assertion: ($rows["{$short} sync-plain"] ?? null) === [
               'responses' => 1,
               'status' => 'HTTP/1.1 200 OK',
               'endsPlain' => true,
            ],
            description: "{$short}: ordinary synchronous request with observed=false emits single 200 OK wire: {$encoded}"
         );

         $encoded = (string) json_encode($rows["{$short} session-skips-handled"] ?? null);
         yield assert(
            assertion: ($rows["{$short} session-skips-handled"] ?? null) === [
               'responses' => 1,
               'status' => 'HTTP/1.1 202 Accepted',
               'hasOob' => true,
               'hasSync' => false,
               'handledCount' => 0,
            ],
            description: "{$short}: Session::Destroy inline out-of-band emission skips Handled event and suppresses sync wire: {$encoded}"
         );

         $encoded = (string) json_encode($rows["{$short} session-open-throw"] ?? null);
         yield assert(
            assertion: ($rows["{$short} session-open-throw"] ?? null) === [
               'responses' => 1,
               'status' => 'HTTP/1.1 200 OK',
               'hasChunk' => true,
               'has500' => false,
               'hasTerminator' => true,
               'escaped' => null,
               'reports' => [['u1174-open-boom', 'Session']],
            ],
            description: "{$short}: Session::Destroy streaming open() followed by throw reports once and never injects a 500 mid-stream: {$encoded}"
         );
      }
   }
);
