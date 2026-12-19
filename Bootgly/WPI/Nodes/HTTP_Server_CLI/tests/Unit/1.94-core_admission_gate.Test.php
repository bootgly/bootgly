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
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Observability;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Exchange;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Telemetry;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Telemetry\Admissions;


/**
 * BUGS ENC-14 / ENC-15 — the core admission has its own gate, and a passive
 * listener never lights the encoders' public gates.
 *
 * Driven over a real connection on a socket pair, decoded by `Decoder_`,
 * through the production encoder (`Encoder_`) and its Test-environment mirror
 * (`Encoder_Testing`). Pinned, for both encoders:
 *
 * - dark: no observer, no listener — the handler sees no Exchange and a
 *   `cache:` route stores its wire;
 * - passive: passive `Received`/`Handled` listeners alone — nothing is
 *   emitted, admitted or mediated: the route still stores its wire;
 * - public-only: a demanding `Received` listener alone, the admission flag
 *   dark — the request gets its own Exchange, bound to the Response, and
 *   keeps its route out of the cache;
 * - core: a booted `Telemetry` (core observer + its passive compatibility
 *   listeners) and two passive probes — the request is admitted (the handler
 *   sees its Exchange on the Request, not bound to the Response) and recorded
 *   once, neither `Received` nor `Handled` is emitted, and the admitted
 *   request is not mediated: its route stores its wire;
 * - core-hit: the next request replays that wire (no handler) and is
 *   recorded too, under its own status;
 * - public: the same plus demanding `Received`/`Handled` listeners — both
 *   events are emitted once, to the passive probes too, and the request is
 *   still recorded once; the request is mediated, so the core leg's stored
 *   wire is flushed, not replayed, and the `cache:` route stores nothing;
 * - foreign: an emitter with no observer while another one has one — the
 *   process-wide admission flag opens nothing for it;
 * - public-core: Telemetry beside a demanding `Received` listener alone — the
 *   listener mediates though a core observer watches its Exchange: the
 *   foreign leg's stored wire is flushed, not replayed, and nothing is stored;
 * - public-only-lit: the public-only leg with the flag lit by other emitters;
 * - persistent beside one-shot: delivering a demanding one-shot `Received`
 *   listener leaves a persistent one emitted to on the next request;
 * - one-shot (ENC-14): a core observer registered after a one-shot demanding
 *   `Received` listener keeps admitting once that listener is gone;
 * - refused: a demanding `Received` listener refuses an observed request —
 *   it is recorded with the status the wire gets (`503`, class `5xx`; a core
 *   observer reads `503`), and wire stored before the lifecycle does not
 *   survive it (the public listener's admission flushes the route cache even
 *   though the request never reaches routing); no leg up to here reported
 *   anything;
 * - thrown: a demanding `Received` listener throws anything else — the
 *   request is answered `500`, recorded under `5xx` (a core observer reads
 *   `500`) and the Throwable reported;
 * - late: a refusal with no observer still closes its Exchange with the
 *   wire's status — an observer registered afterwards reads `503`;
 * - health: a core-only request that never reaches routing (the health
 *   endpoint, no public listener at all) is recorded and flushes nothing —
 *   the stored wire still replays.
 */
return new Test(
   description: 'ENC-14/ENC-15: core admission has its own gate; passive listeners never light the public gates',
   test: new Assertions(Case: function (): Generator {
      // ! Statics this case writes — directly or through the encoders
      $OldEmitter = Emitter::$Instance;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $OldHandler = isset(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isset(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldEnvironment = SAPI::$Environment;
      $oldIndex = SAPI::$testIndexHeader;
      $OldProtocols = HTTP_Server_CLI::$protocols;
      $oldHTTP2 = HTTP_Server_CLI::$enableHTTP2;
      $oldHealth = HTTP_Server_CLI::$health;
      $OldReporters = Throwables::$reporters;
      $WPI = WPI;
      $slots = ['Request', 'Response', 'Router'];
      // ! Whether a WPI slot is bound to its server static — a constructed
      //   server binds them — so the binding this case makes is undone
      //   exactly as it found it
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
      $bound = [];
      $OldSlots = [];
      $OldStatics = [];
      foreach ($slots as $slot) {
         $bound[$slot] = $Bound($slot);
         $OldSlots[$slot] = $WPI->{$slot} ?? null;
         $OldStatics[$slot] = isset(HTTP_Server_CLI::${$slot}) ? HTTP_Server_CLI::${$slot} : null;
      }
      // ! The lifecycle registries the encoders and Telemetry fill
      $Registries = [
         new ReflectionProperty(Exchange::class, 'Snapshots'),
         new ReflectionProperty(Exchange::class, 'Context'),
         new ReflectionProperty(Exchange::class, 'Package'),
         new ReflectionProperty(Exchange::class, 'Request'),
         new ReflectionProperty(Exchange::class, 'Exchange'),
         new ReflectionProperty(Admissions::class, 'Emitters'),
      ];
      $RegistryState = [];
      foreach ($Registries as $index => $Registry) {
         $RegistryState[$index] = $Registry->getValue();
      }
      $oldAdmitting = Admissions::$admitting;
      $oldEntries = Cache::$entries;
      $oldBytes = Cache::$bytes;
      $oldURIs = Cache::$URIs;
      $oldGeneration = Cache::$generation;
      // ! Snapshot only per-request replay/admission roots — never touch
      //   worker-bound IS_REFERENCE aliases (Pool, Tainted, deferrals,
      //   pressured, bound, Scrub, ScrubAll, meminfo).
      $EncoderReflection = new ReflectionClass(Encoder_::class);
      $encoderProperties = [
         'wire',
         'Admitted',
         'admittedBody',
         'admittedFields',
         'admittedPrepared',
         'admittedQueued',
         'admittedMasked',
         'admittedType',
         'admittedPreset',
         'admittedCode',
         'admittedHints',
         'admittedStream',
         'admittedChunked',
         'admittedEncoded',
         'adopted',
         'handled',
         'mutated',
         'observed',
         'mediated',
         'guarded',
      ];
      $EncoderState = [];
      foreach ($encoderProperties as $name) {
         $Property = $EncoderReflection->getProperty($name);
         if ($Property->isInitialized()) {
            $EncoderState[$name] = $Property->getValue();
         }
      }

      $Sockets = [];
      $Connections = [];
      $port = 40940;

      $Open = static function () use (&$Sockets, &$Connections, &$port): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('U194 could not open a socket pair.');
         }
         [$Server, $Client] = $Pair;
         stream_set_blocking($Server, false);
         stream_set_blocking($Client, false);
         $Sockets[] = $Server;
         $Sockets[] = $Client;
         $Connection = new Connection($Server, '127.0.0.1', ++$port);
         $Connections[] = $Connection;

         return [$Server, $Client, $Connection];
      };
      $Drain = static function (mixed $Client): string {
         $wire = '';
         while (($chunk = @fread($Client, 65_536)) !== false && $chunk !== '') {
            $wire .= $chunk;
         }

         return $wire;
      };

      // ! What the handler saw, per request
      $handled = 0;
      $exchanged = null;
      $attached = null;
      // @ One request through the encoder under test
      // ! `$fresh: false` keeps the worker's Response, as a server does between
      //   requests (the test encoder drops its `Date` preset on the first one)
      $Send = static function (string $path, bool $fresh = true) use ($Open, $Drain, &$handled, &$exchanged, &$attached): array {
         if ($fresh) {
            HTTP_Server_CLI::$Response = new Response;
         }
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$testIndexHeader = null;
         $handled = 0;
         $exchanged = null;
         $attached = null;

         [$Server, $Client, $Connection] = $Open();
         fwrite($Client, "GET {$path} HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $escaped = null;
         try {
            $Connection->reading($Server);
         }
         catch (Throwable $Throwable) {
            $escaped = $Throwable::class;
         }
         $wire = $Drain($Client);

         return [
            'escaped' => $escaped,
            'status' => strstr($wire, "\r\n", true) ?: $wire,
            'handled' => $handled,
            'exchange' => $exchanged,
            'bound' => $attached,
         ];
      };
      // ! A fresh emitter with passive probes on both public events
      $Probe = static function (array &$counts): Emitter {
         $Emitter = new Emitter;
         $Emitter->listen(RequestEvents::Received, static function () use (&$counts): void {
            $counts['received']++;
         }, passive: true);
         $Emitter->listen(RequestEvents::Handled, static function () use (&$counts): void {
            $counts['handled']++;
         }, passive: true);

         return $Emitter;
      };
      $Gather = static function (Observability $Observability): array {
         $metrics = $Observability->gather()->metrics;
         $classes = [];
         foreach ($metrics['http_responses_total']['series'] ?? [] as $Series) {
            // ? Every class is declared at zero: only the recorded ones count
            if ($Series['value'] > 0) {
               $classes[$Series['labels']['class']] = $Series['value'];
            }
         }

         return [
            'total' => $metrics['http_requests_total']['series'][0]['value'],
            'flight' => $metrics['http_requests_in_flight']['series'][0]['value'],
            'classes' => $classes,
         ];
      };
      $Mediated = $EncoderReflection->getProperty('mediated');
      // ! A core observer of the status each admitted exchange finishes with
      $Codes = static function (array &$codes): void {
         Admissions::listen(Emitter::$Instance, static function (Exchange $Exchange) use (&$codes): void {
            $Exchange->observe(static function (Exchange $Exchange, null|int $code) use (&$codes): void {
               $codes[] = $code;
            });
         });
      };

      $oldAlarm = pcntl_alarm(0);

      try {
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$Decoder = new Decoder_;
         HTTP_Server_CLI::$protocols = Protocols::HTTP1;
         HTTP_Server_CLI::$enableHTTP2 = false;
         SAPI::$Environment = Environments::Test;
         // ! The Router reads the current exchange through WPI, bound to the
         //   server's statics as the server binds it at boot
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Response = new Response;
         HTTP_Server_CLI::$Router = new Router;
         $WPI->Request = &HTTP_Server_CLI::$Request;
         $WPI->Response = &HTTP_Server_CLI::$Response;
         $WPI->Router = &HTTP_Server_CLI::$Router;
         $reports = [];
         Throwables::$reporters = [
            static function (Throwable $Throwable) use (&$reports): void {
               $class = $Throwable::class;
               $reports[] = "{$class}: {$Throwable->getMessage()}";
            },
         ];
         SAPI::$Handler = static function (
            Request $Request,
            Response $Response,
            Router $Router,
         ) use (&$handled, &$exchanged, &$attached): Generator {
            $Answer = static function (Request $Request, Response $Response) use (&$handled, &$exchanged, &$attached): Response {
               $handled++;
               $Exchange = Exchange::fetch($Request);
               $exchanged = $Exchange instanceof Exchange;
               // ! Only a public Received listener binds the admitted Exchange
               //   to the Response before routing
               $attached = $Exchange !== null && Exchange::fetch($Response) === $Exchange;

               return $Response(body: 'answered');
            };

            yield $Router->route('/cached', $Answer, GET, cache: ['TTL' => 60]);
            yield $Router->route('/plain', $Answer, GET);
         };

         foreach ([Encoder_::class, Encoder_Testing::class] as $class) {
            TCP_Server_CLI::$Encoder = new $class;
            $short = substr($class, strrpos($class, '\\') + 1);
            $production = $class === Encoder_::class;
            // ! Each encoder starts with no core observer registered anywhere
            Admissions::$admitting = false;

            // # dark — nothing observes the request
            Cache::flush();
            Emitter::$Instance = new Emitter;
            $row = $Send('/cached');
            $row['stored'] = count(Cache::$entries);
            $row['mediated'] = $production ? $Mediated->getValue() : null;
            $rows = ['dark' => $row];

            // # passive — passive probes alone, no observer
            Cache::flush();
            $counts = ['received' => 0, 'handled' => 0];
            Emitter::$Instance = $Probe($counts);
            $row = $Send('/cached');
            $row['stored'] = count(Cache::$entries);
            $row['mediated'] = $production ? $Mediated->getValue() : null;
            $rows['passive'] = [...$row, 'counts' => $counts];

            // # public-only — a demanding Received listener alone, the flag dark
            Cache::flush();
            $seen = 0;
            Emitter::$Instance = new Emitter;
            Emitter::$Instance->listen(RequestEvents::Received, static function () use (&$seen): void {
               $seen++;
            });
            $row = $Send('/cached');
            $row['stored'] = count(Cache::$entries);
            $row['mediated'] = $production ? $Mediated->getValue() : null;
            $rows['public-only'] = [...$row, 'seen' => $seen, 'admitting' => Admissions::$admitting];

            // # core — Telemetry booted, passive probes only
            Cache::flush();
            $counts = ['received' => 0, 'handled' => 0];
            Emitter::$Instance = $Probe($counts);
            $Observability = new Observability(collectors: false);
            new Telemetry($Observability)->boot();
            $gates = [
               'received' => isSet(Emitter::$Instance->demands[spl_object_id(RequestEvents::Received)]),
               'handled' => isSet(Emitter::$Instance->demands[spl_object_id(RequestEvents::Handled)]),
               'admitting' => Admissions::$admitting,
            ];
            $row = $Send('/cached');
            $row['stored'] = count(Cache::$entries);
            $row['mediated'] = $production ? $Mediated->getValue() : null;
            $rows['core'] = [...$row, 'gates' => $gates, 'counts' => $counts, 'metrics' => $Gather($Observability)];
            // # core-hit — the stored wire replays as is, and the hit is recorded
            $row = $Send('/cached', fresh: false);
            $row['mediated'] = $production ? $Mediated->getValue() : null;
            $rows['core-hit'] = [...$row, 'counts' => $counts, 'metrics' => $Gather($Observability)];

            // # public — Telemetry booted beside demanding listeners
            $counts = ['received' => 0, 'handled' => 0];
            $demanded = ['received' => 0, 'handled' => 0];
            Emitter::$Instance = $Probe($counts);
            Emitter::$Instance->listen(RequestEvents::Received, static function () use (&$demanded): void {
               $demanded['received']++;
            });
            Emitter::$Instance->listen(RequestEvents::Handled, static function () use (&$demanded): void {
               $demanded['handled']++;
            });
            $Observability = new Observability(collectors: false);
            new Telemetry($Observability)->boot();
            // ! The core leg's wire is still stored: the public listener's
            //   admission flushes it, and the listener mediates beside the
            //   core observer — the route runs and stores nothing
            $primed = count(Cache::$entries);
            $row = $Send('/cached');
            $row['stored'] = count(Cache::$entries);
            $row['mediated'] = $production ? $Mediated->getValue() : null;
            $rows['public'] = [
               ...$row, 'primed' => $primed, 'counts' => $counts, 'demanded' => $demanded,
               'metrics' => $Gather($Observability),
            ];

            // # foreign — the flag is lit by other emitters; this one has no observer
            Cache::flush();
            Emitter::$Instance = new Emitter;
            $row = $Send('/cached');
            $row['stored'] = count(Cache::$entries);
            $row['mediated'] = $production ? $Mediated->getValue() : null;
            $rows['foreign'] = [...$row, 'admitting' => Admissions::$admitting];

            // # public-core — Telemetry beside a demanding Received listener only
            // ! No demanding Handled listener: the Received listener alone
            //   must mediate, though a core observer watches its Exchange.
            //   The foreign leg's stored wire is flushed, never replayed.
            $counts = ['received' => 0, 'handled' => 0];
            $seen = 0;
            Emitter::$Instance = $Probe($counts);
            Emitter::$Instance->listen(RequestEvents::Received, static function () use (&$seen): void {
               $seen++;
            });
            $Observability = new Observability(collectors: false);
            new Telemetry($Observability)->boot();
            $primed = count(Cache::$entries);
            $row = $Send('/cached');
            $row['stored'] = count(Cache::$entries);
            $row['mediated'] = $production ? $Mediated->getValue() : null;
            $rows['public-core'] = [
               ...$row, 'primed' => $primed, 'seen' => $seen, 'counts' => $counts,
               'metrics' => $Gather($Observability),
            ];

            // # public-only-lit — the same listener, the flag lit by other emitters
            Cache::flush();
            $seen = 0;
            Emitter::$Instance = new Emitter;
            Emitter::$Instance->listen(RequestEvents::Received, static function () use (&$seen): void {
               $seen++;
            });
            $row = $Send('/cached');
            $row['stored'] = count(Cache::$entries);
            $row['mediated'] = $production ? $Mediated->getValue() : null;
            $rows['public-only-lit'] = [...$row, 'seen' => $seen, 'admitting' => Admissions::$admitting];

            // # persistent beside one-shot — the one-shot's delivery keeps the demand
            $persistent = 0;
            Emitter::$Instance = new Emitter;
            Emitter::$Instance->listen(RequestEvents::Received, static function (): void {}, once: true);
            Emitter::$Instance->listen(RequestEvents::Received, static function () use (&$persistent): void {
               $persistent++;
            });
            $first = $Send('/plain');
            $second = $Send('/plain');
            $rows['persistent'] = [
               'statuses' => [$first['status'], $second['status']],
               'persistent' => $persistent,
            ];

            // # one-shot — ENC-14: the gate does not borrow a removable listener
            Admissions::$admitting = false;
            $admitted = 0;
            $once = 0;
            Emitter::$Instance = new Emitter;
            Emitter::$Instance->listen(RequestEvents::Received, static function () use (&$once): void {
               $once++;
            }, once: true);
            Admissions::listen(Emitter::$Instance, static function (Exchange $Exchange) use (&$admitted): void {
               $admitted++;
            });
            $first = $Send('/plain');
            $second = $Send('/plain');
            $rows['one-shot'] = [
               'statuses' => [$first['status'], $second['status']],
               'exchanges' => [$first['exchange'], $second['exchange']],
               'admitted' => $admitted,
               'once' => $once,
               'listened' => Emitter::$Instance->check(RequestEvents::Received),
            ];

            // # refused — an observed request refused before routing
            Cache::flush();
            Emitter::$Instance = new Emitter;
            $Send('/cached');
            $primed = count(Cache::$entries);
            Emitter::$Instance = new Emitter;
            $Observability = new Observability(collectors: false);
            new Telemetry($Observability)->boot();
            Emitter::$Instance->listen(RequestEvents::Received, static function (): never {
               throw new Refusal('U194 refusal');
            }, once: true);
            $codes = [];
            $Codes($codes);
            $refusal = $Send('/plain');
            $flushed = count(Cache::$entries);
            // ! Unobserved again: a surviving entry would be replayed here
            Emitter::$Instance = new Emitter;
            $replay = $Send('/cached');
            $rows['refused'] = [
               'primed' => $primed,
               'status' => $refusal['status'],
               'handled' => $refusal['handled'],
               'metrics' => $Gather($Observability),
               'codes' => $codes,
               'stored' => $flushed,
               'replayed' => $replay['handled'] === 0,
               // ! Nothing any leg so far reported — the thrown leg resets it
               'reports' => $reports,
            ];

            // # thrown — an observed request a listener fails on before routing
            Emitter::$Instance = new Emitter;
            $Observability = new Observability(collectors: false);
            new Telemetry($Observability)->boot();
            Emitter::$Instance->listen(RequestEvents::Received, static function (): never {
               throw new RuntimeException('U194 listener failure');
            }, once: true);
            $codes = [];
            $Codes($codes);
            $reports = [];
            $failure = $Send('/plain');
            $rows['thrown'] = [
               'escaped' => $failure['escaped'],
               'status' => $failure['status'],
               'handled' => $failure['handled'],
               'metrics' => $Gather($Observability),
               'codes' => $codes,
               'reports' => $reports,
            ];
            $reports = [];

            // # late — an unobserved refusal still closes its Exchange with the
            //   status the wire gets: an observer registered afterwards reads it
            Emitter::$Instance = new Emitter;
            $Kept = null;
            Emitter::$Instance->listen(RequestEvents::Received, static function (Emission $Emission) use (&$Kept): never {
               $Kept = Exchange::fetch($Emission->payload[0]);
               throw new Refusal('U194 late refusal');
            }, once: true);
            $late = $Send('/plain');
            $lateCodes = [];
            $Kept?->observe(static function (Exchange $Exchange, null|int $code) use (&$lateCodes): void {
               $lateCodes[] = $code;
            });
            $rows['late'] = [
               'status' => $late['status'],
               'handled' => $late['handled'],
               'kept' => $Kept instanceof Exchange,
               'codes' => $lateCodes,
            ];
            $Kept = null;

            // # health — a core-only request that never reaches routing flushes
            //   nothing: the wire stored before it still replays
            Cache::flush();
            Emitter::$Instance = new Emitter;
            $Send('/cached');
            $primed = count(Cache::$entries);
            Emitter::$Instance = new Emitter;
            $Observability = new Observability(collectors: false);
            new Telemetry($Observability)->boot();
            HTTP_Server_CLI::$health = '/health';
            $probe = $Send('/health');
            HTTP_Server_CLI::$health = $oldHealth;
            $flushed = count(Cache::$entries);
            Emitter::$Instance = new Emitter;
            $replay = $Send('/cached');
            $rows['health'] = [
               'primed' => $primed,
               'status' => $probe['status'],
               'handled' => $probe['handled'],
               'total' => $Gather($Observability)['total'],
               'stored' => $flushed,
               'replayed' => $replay['handled'] === 0,
            ];

            $mediated = $production ? true : null;
            $unmediated = $production ? false : null;
            $answered = ['escaped' => null, 'status' => 'HTTP/1.1 200 OK', 'handled' => 1];

            yield new Assertion(
               description: "{$short}: dark, passive, public-only, core, core-hit, public, foreign, public-core, public-only-lit, persistent, one-shot, refused, thrown, late and health legs",
               fallback: 'A gate leg diverged: ' . json_encode($rows)
            )
               ->expect([...$rows, 'reports' => $reports])
               ->to->be([
                  'dark' => [...$answered, 'exchange' => false, 'bound' => false, 'stored' => 1, 'mediated' => $unmediated],
                  'passive' => [
                     ...$answered, 'exchange' => false, 'bound' => false, 'stored' => 1, 'mediated' => $unmediated,
                     'counts' => ['received' => 0, 'handled' => 0],
                  ],
                  'public-only' => [
                     ...$answered, 'exchange' => true, 'bound' => true, 'stored' => 0, 'mediated' => $mediated,
                     'seen' => 1, 'admitting' => false,
                  ],
                  'core' => [
                     ...$answered, 'exchange' => true, 'bound' => false, 'stored' => 1, 'mediated' => $unmediated,
                     'gates' => ['received' => false, 'handled' => false, 'admitting' => true],
                     'counts' => ['received' => 0, 'handled' => 0],
                     'metrics' => ['total' => 1.0, 'flight' => 0.0, 'classes' => ['2xx' => 1.0]],
                  ],
                  'core-hit' => [
                     'escaped' => null, 'status' => 'HTTP/1.1 200 OK', 'handled' => 0,
                     'exchange' => null, 'bound' => null, 'mediated' => $unmediated,
                     'counts' => ['received' => 0, 'handled' => 0],
                     'metrics' => ['total' => 2.0, 'flight' => 0.0, 'classes' => ['2xx' => 2.0]],
                  ],
                  'public' => [
                     ...$answered, 'exchange' => true, 'bound' => true, 'stored' => 0, 'mediated' => $mediated,
                     'primed' => 1,
                     'counts' => ['received' => 1, 'handled' => 1],
                     'demanded' => ['received' => 1, 'handled' => 1],
                     'metrics' => ['total' => 1.0, 'flight' => 0.0, 'classes' => ['2xx' => 1.0]],
                  ],
                  'foreign' => [
                     ...$answered, 'exchange' => false, 'bound' => false, 'stored' => 1, 'mediated' => $unmediated,
                     'admitting' => true,
                  ],
                  'public-core' => [
                     ...$answered, 'exchange' => true, 'bound' => true, 'stored' => 0, 'mediated' => $mediated,
                     'primed' => 1, 'seen' => 1,
                     'counts' => ['received' => 1, 'handled' => 0],
                     'metrics' => ['total' => 1.0, 'flight' => 0.0, 'classes' => ['2xx' => 1.0]],
                  ],
                  'public-only-lit' => [
                     ...$answered, 'exchange' => true, 'bound' => true, 'stored' => 0, 'mediated' => $mediated,
                     'seen' => 1, 'admitting' => true,
                  ],
                  'persistent' => [
                     'statuses' => ['HTTP/1.1 200 OK', 'HTTP/1.1 200 OK'],
                     'persistent' => 2,
                  ],
                  'one-shot' => [
                     'statuses' => ['HTTP/1.1 200 OK', 'HTTP/1.1 200 OK'],
                     'exchanges' => [true, true],
                     'admitted' => 2,
                     'once' => 1,
                     'listened' => false,
                  ],
                  'refused' => [
                     'primed' => 1,
                     'status' => 'HTTP/1.1 503 Service Unavailable',
                     'handled' => 0,
                     'metrics' => ['total' => 1.0, 'flight' => 0.0, 'classes' => ['5xx' => 1.0]],
                     'codes' => [503],
                     'stored' => 0,
                     'replayed' => false,
                     'reports' => [],
                  ],
                  'thrown' => [
                     'escaped' => null,
                     'status' => 'HTTP/1.1 500 Internal Server Error',
                     'handled' => 0,
                     'metrics' => ['total' => 1.0, 'flight' => 0.0, 'classes' => ['5xx' => 1.0]],
                     'codes' => [500],
                     'reports' => ['RuntimeException: U194 listener failure'],
                  ],
                  'late' => [
                     'status' => 'HTTP/1.1 503 Service Unavailable',
                     'handled' => 0,
                     'kept' => true,
                     'codes' => [503],
                  ],
                  'health' => [
                     'primed' => 1,
                     'status' => 'HTTP/1.1 200 OK',
                     'handled' => 0,
                     'total' => 1.0,
                     'stored' => 1,
                     'replayed' => true,
                  ],
                  'reports' => [],
               ])
               ->assert();
         }
      }
      finally {
         foreach ($Connections as $Connection) {
            try {
               $Connection->close();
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

         foreach ($EncoderState as $name => $value) {
            $EncoderReflection->getProperty($name)->setValue(null, $value);
         }
         Cache::$entries = $oldEntries;
         Cache::$bytes = $oldBytes;
         Cache::$URIs = $oldURIs;
         Cache::$generation = $oldGeneration;
         Admissions::$admitting = $oldAdmitting;
         foreach ($Registries as $index => $Registry) {
            $Registry->setValue(null, $RegistryState[$index]);
         }
         Throwables::$reporters = $OldReporters;
         // ! Undo the binding first, then restore each slot as it was found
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
         Emitter::$Instance = $OldEmitter;
         SAPI::$Environment = $OldEnvironment;
         SAPI::$testIndexHeader = $oldIndex;
         HTTP_Server_CLI::$protocols = $OldProtocols;
         HTTP_Server_CLI::$enableHTTP2 = $oldHTTP2;
         HTTP_Server_CLI::$health = $oldHealth;
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($OldMiddlewares !== null) {
            SAPI::$Middlewares = $OldMiddlewares;
         }
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         if ($oldAlarm > 0) {
            pcntl_alarm($oldAlarm);
         }
      }
   })
);
