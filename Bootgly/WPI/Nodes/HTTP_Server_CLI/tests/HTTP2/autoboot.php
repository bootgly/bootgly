<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2;


use const BOOTGLY_ROOT_DIR;
use function count;
use function define;
use function defined;
use function fclose;
use function fopen;
use function ftruncate;
use function glob;
use function is_array;
use function is_file;
use function json_decode;
use function json_encode;
use function min;
use function sha1_file;
use function sprintf;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function strpos;
use function strtok;
use function substr;
use function unlink;
use function usleep;
use Closure;
use Generator;
use InvalidArgumentException;
use RuntimeException;

use const Bootgly\WPI;
use Bootgly\ABI\Context;
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Suite;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Modules\HTTP\Client\SSE as ClientSSE;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response as ClientResponse;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\HTTP as HTTPResource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\SSE;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authenticating;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authentication;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authentication\Bearer;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\BodyParser;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Compression;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Decompression;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Deferred\Routes;


return new Suite(
   // * Config
   autoBoot: function (Suite|null $Suite = null): true {
      Display::show(Display::NONE);

      // @ A project context is required for the process state lock.
      if ( ! defined('BOOTGLY_PROJECT') ) {
         // ! A copy: the suites of one process share it, and some cases write in it
         $projectFile = BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/fixtures/demo_project.php';
         $TestProject = require $projectFile;
         define('BOOTGLY_PROJECT', $TestProject);
      }
      $largeFile = BOOTGLY_PROJECT->path . 'statics/h2-s4-large.bin';
      if (is_file($largeFile) === false) {
         $Handler = fopen($largeFile, 'wb');
         if ($Handler !== false) {
            ftruncate($Handler, 17 * 1024 * 1024);
            fclose($Handler);
         }
      }

      // @ Boot the HTTP server in Test mode with a fixed echo handler —
      //   the HTTP/2 client specs speak raw frames (prior knowledge).
      $HTTP_Server_CLI = new HTTP_Server_CLI(Mode: Modes::Test);
      $HTTP_Server_CLI->configure(new HTTP_Server_CLI\Configs(
         host: '0.0.0.0',
         port: 8085,
         workers: 1,
         health: '/health'
      ));
      // ! SSE teardown observability — Close hooks stamp these flags; the
      //   report routes read them (same worker: workers = 1)
      $hooked = 'pending';
      $holdHooks = 0;
      $capSent = 'pending';
      $capHooks = 0;
      // ! ENC-12 over h2: the Received gate is armed once, by the first case
      //   that needs it (6.12; 8.6 and 8.7 re-arm only to pick the encoder)
      $armed = false;
      // ! Worker buffer pressure (7.6): the reservation `/pressure/<n>`
      //   takes, held until `/pressure-restore` releases it
      $Pressure = null;
      // ! Stream teardown (7.6): one owner `/pressure/<n>` attaches to its
      //   stream (`Ownership`) — closing the stream notifies it, and it
      //   counts the notifications; `/streams-report` reads the count and
      //   starts it again
      $Teardown = new class implements Disconnecting {
         public int $calls = 0;

         public function disconnect (): void
         {
            $this->calls++;
         }
      };
      // ! Connection buffer pressure (7.7): the per-connection cap
      //   `/connection-pressure/<n>` lowered, kept until
      //   `/connection-pressure-restore` puts it back
      $connectionCap = null;
      // ! Head hygiene after the response (8.6): the Requests a handler or a
      //   Received listener kept past their stream, by name, until
      //   `/hygiene/report` reads them back and lets them go
      $Retained = [];
      // ! The deferring mode of Authentication over h2: a Bearer lookup
      //   that suspends — longer for alice than for bob, past the 1.5 s
      //   guard bound for `tok-slow`; any other token is refused. The 503
      //   proves the guard bound only while no generation deadline is
      //   shorter than that lookup (`Response::$deferredTimeout` 0 here):
      //   one would answer first and hide a missing bound
      $Mode = new Authentication(new Authenticating(new Bearer(
         Resolver: static function (string $token, Request $Request): mixed {
            $identity = ['tok-alice' => 'alice', 'tok-bob' => 'bob'][$token] ?? null;
            $seconds = match (true) {
               $token === 'tok-slow' => 3.0,
               $identity === 'alice' => 0.4,
               default => 0.1
            };
            $WPI = WPI;
            Routes::park($WPI->Response, $seconds);

            return $identity;
         }
      )), deferred: true, timeout: 1.5);
      $Decompression = new Decompression;
      $DecompressionLayered = new Decompression(maxLayers: 2);
      // ! Phase 6 (`RSRC-21`): Close-hook observations keyed by stream tag
      $rsrc21Closed = [];
      $HTTP_Server_CLI->on(
         Events::RequestReceived,
         static function (Request $Request, Response $Response, Router $Router) use (&$hooked, &$holdHooks, &$capSent, &$capHooks, &$armed, &$Pressure, &$connectionCap, &$Retained, &$rsrc21Closed, $Teardown, $Mode, $Decompression, $DecompressionLayered): Generator {
            // @ Phase 5 live HTTP/2 server streaming routes (8.12) — declared via
            //   a streamed Router group (`stream: true` inherited by all children)
            //   and warmed automatically in `HTTP_Server_CLI::wire()` before stream 1
            yield $Router->route('/stream/:*', static function () use ($Router, $Decompression): Generator {
               yield $Router->route('auth', static fn (Request $Request, Response $Response): Response => $Response(code: 401, body: 'unauthorized'));
               yield $Router->route('duplex', static fn (Request $Request, Response $Response): Response => $Response->defer(
                  static function (Response $Response, Request $Snapshot): void {
                     $Writer = $Response->open(code: 200, headers: ['Content-Type' => 'text/plain']);
                     $total = 0;
                     while (($chunk = $Snapshot->Body->read()) !== null) {
                        $total += strlen($chunk);
                        $Writer->write("[{$chunk}]");
                     }
                     $seen = $Snapshot->Body->trailers['x-req-trailer'] ?? 'none';
                     $Writer->close([
                        'x-req-seen' => is_array($seen) ? $seen[0] : $seen,
                        'x-total' => (string) $total,
                     ]);
                  }
               ));
               yield $Router->route('echo', static fn (Request $Request, Response $Response): Response => $Response->defer(
                  static function (Response $Response, Request $Snapshot): void {
                     $body = '';
                     while (($chunk = $Snapshot->Body->read()) !== null) {
                        $body .= $chunk;
                     }
                     $Response->send($body);
                  }
               ));
               yield $Router->route('limit', static fn (Request $Request, Response $Response): Response => $Response->defer(
                  static function (Response $S, Request $Snap): void {
                     while ($Snap->Body->read() !== null) {
                     }
                     $S->send('ok');
                  }
               ), middlewares: [new BodyParser(maxSize: 64)]);
               yield $Router->route('unread', static fn (Request $Request, Response $Response): Response => $Response->defer(
                  static function (Response $Response): void {
                     $Response->sleep(10);
                     $Response->send('done');
                  }
               ));
               yield $Router->route('phase6b-end', static fn (Request $Request, Response $Response): Response => $Response->defer(
                  static function (Response $R): void {
                     $R->Stream->end(
                        trailers: ['grpc-status' => '16', 'grpc-message' => 'unauthenticated'],
                        type: 'application/grpc',
                     );
                  }
               ));
               yield $Router->route('phase6b-decomp', static fn (Request $Request, Response $Response): Response => $Response->defer(
                  static function (Response $R, Request $Snap): void {
                     $body = '';
                     while (($chunk = $Snap->Body->read()) !== null) {
                        $body .= $chunk;
                     }
                     $R->send("decomp-pass={$body}");
                  }
               ), middlewares: [$Decompression]);
            }, methods: 'POST', stream: true);

            yield $Router->route('/*', static function (Request $Request, Response $Response) use (&$hooked, &$holdHooks, &$capSent, &$capHooks, &$armed, &$Pressure, &$connectionCap, &$Retained, &$rsrc21Closed, $Teardown, $Mode, $Decompression, $DecompressionLayered): Response {
            if ($Request->URI === '/decompression' || $Request->URI === '/decompression/layered') {
               $Middleware = $Request->URI === '/decompression/layered' ? $DecompressionLayered : $Decompression;

               return $Middleware->process($Request, $Response, static function (Request $Request, Response $Response): Response {
                  return $Response->send((string) json_encode([
                     'input' => $Request->input(),
                     'enc' => $Request->Header->get('Content-Encoding'),
                     'len' => $Request->Header->get('Content-Length'),
                     'bodyLength' => $Request->Body->length,
                     'raw' => $Request->raw,
                  ]));
               });
            }
            if ($Request->URI === '/auth-mode') {
               return $Mode->process($Request, $Response, static function (Request $Request, Response $Response): Response {
                  $Generation = Cancellation::fetch($Request);
                  $snapshot = $Generation !== null && $Generation->check() === false ? 'yes' : 'no';

                  return $Response->send("identity={$Request->identity};snapshot={$snapshot}");
               });
            }

            // @ Sized bodies for the flow-control and DATA-framing specs
            //   (7.1-7.4): `/sized/<n>` answers n bytes (capped at 2 MiB)
            //   whose every 8-byte block spells its own offset in hex — a
            //   lost, duplicated or reordered DATA byte changes the body
            if (str_starts_with($Request->URI, '/sized/')) {
               $size = min((int) substr($Request->URI, 7), 2 * 1024 * 1024);
               $body = '';
               for ($offset = 0; $offset < $size; $offset += 8) {
                  $body .= sprintf('%08x', $offset);
               }

               return $Response->send(substr($body, 0, $size));
            }

            // @ Application framing over h2 (7.5): every Header insertion
            //   source supplies Content-Length and Transfer-Encoding in mixed
            //   case — the HTTP/2 encoder owns both. The presets are
            //   worker-persistent: `/framing-restore` removes them. The
            //   encoder masks the framing presets on the wire, so a
            //   non-framing one rides beside them (`X-Framing-Preset`) — its
            //   absence is what shows the removal
            if ($Request->URI === '/framing') {
               $Response(
                  code: 200,
                  headers: [
                     'transfer-encoding' => 'chunked',
                     'content-length' => '999',
                     'X-Framing-Control' => 'preserved',
                  ],
                  body: 'abc',
               );

               $Response->Header->set('Content-Length', '123');
               $Response->Header->append('content-length', '7');
               $Response->Header->queue('CONTENT-LENGTH', '77');
               $Response->Header->preset('CoNtEnT-LeNgTh', '55');

               $Response->Header->set('Transfer-Encoding', 'identity');
               $Response->Header->append('transfer-encoding', 'gzip');
               $Response->Header->queue('TRANSFER-ENCODING', 'compress');
               $Response->Header->preset('TrAnSfEr-EnCoDiNg', 'deflate');

               $Response->Header->preset('X-Framing-Preset', 'live');

               return $Response;
            }

            if ($Request->URI === '/framing-restore') {
               $Response->Header->preset('CoNtEnT-LeNgTh', null);
               $Response->Header->preset('TrAnSfEr-EnCoDiNg', null);
               $Response->Header->preset('X-Framing-Preset', null);

               return $Response->send('restored');
            }

            // @ Content-Length alone (7.5): prepare, set, append and queue
            //   supply it, no Transfer-Encoding — the h2 branch skips own()
            //   only when no framing header was sourced, so a lone
            //   Content-Length must still be owned
            if ($Request->URI === '/framing-length') {
               $Response(
                  code: 200,
                  headers: [
                     'content-length' => '999',
                     'X-Framing-Control' => 'preserved',
                  ],
                  body: 'abc',
               );

               $Response->Header->set('Content-Length', '123');
               $Response->Header->append('content-length', '7');
               $Response->Header->queue('CONTENT-LENGTH', '77');

               return $Response;
            }

            // @ Worker buffer pressure (7.6): `/pressure/<n>` attaches the
            //   teardown owner to its stream, then reserves all but 8 KiB of
            //   the worker's Buffers budget — room for request heads, not for
            //   the n-octet body (n ≤ 16,384) it then answers. Taken in the
            //   handler, the hold is exact when the encoder reserves that
            //   body; it lasts until `/pressure-restore`
            if (str_starts_with($Request->URI, '/pressure/')) {
               $Package = Closure::bind(fn (): null|Packages => $this->Package, $Response, Response::class)();
               $H2 = $Package?->decoded;
               if ($H2 instanceof Decoder_HTTP2 && isSet($H2->Streams[$Request->stream])) {
                  Ownership::attach($H2->Streams[$Request->stream], $Teardown);
               }

               $Pressure ??= new Buffers;
               $Pressure->reserve($Pressure->available - 8192);

               return $Response->send(str_repeat('p', min((int) substr($Request->URI, 10), 16384)));
            }

            if ($Request->URI === '/pressure-restore') {
               $Pressure?->release();
               $Pressure = null;

               return $Response->send('restored');
            }

            // @ Stream census (7.6): `/streams-report` answers how many
            //   streams its connection holds (`Decoder_HTTP2::$Streams`, its
            //   own included) and how many stream teardowns notified the
            //   `/pressure/<n>` owner since the last report — the count
            //   starts again from 0
            if ($Request->URI === '/streams-report') {
               $Package = Closure::bind(fn (): null|Packages => $this->Package, $Response, Response::class)();
               $H2 = $Package?->decoded;
               $streams = $H2 instanceof Decoder_HTTP2 ? count($H2->Streams) : 0;
               $teardowns = $Teardown->calls;
               $Teardown->calls = 0;

               return $Response->send("streams={$streams};teardowns={$teardowns}");
            }

            // @ Connection buffer pressure (7.7): `/connection-pressure/<n>`
            //   lowers the per-connection cap (`TCP_Server_CLI::$maxPendingBytes`)
            //   to what this connection holds plus the weight of the n-octet
            //   body (n ≤ 16,384) it then answers, less one octet: room one
            //   octet short of that body; the worker budget keeps its room.
            //   What the connection holds is summed here ledger by ledger —
            //   its receive carry, its HPACK table, each stream's head and
            //   tail — never through `Decoder_HTTP2::weigh()`, the measure
            //   `permit()` applies: the body is refused only while that
            //   measure reaches this sum, so one that leaves out a non-empty
            //   ledger admits it. The cap stays lowered until
            //   `/connection-pressure-restore`
            if (str_starts_with($Request->URI, '/connection-pressure/')) {
               $size = min((int) substr($Request->URI, 21), 16384);
               $Package = Closure::bind(fn (): null|Packages => $this->Package, $Response, Response::class)();
               $H2 = $Package?->decoded;
               if ($H2 instanceof Decoder_HTTP2) {
                  $held = $H2->Buffers->retained + $H2->HPACKBuffers->retained;
                  // ! One token per stream: its head plus its tail
                  foreach ($H2->Streams as $Stream) {
                     $held += $Stream->Buffers->retained;
                  }

                  $connectionCap ??= TCP_Server_CLI::$maxPendingBytes;
                  TCP_Server_CLI::$maxPendingBytes = $held + Buffers::weigh($size) - 1;
               }

               return $Response->send(str_repeat('c', $size));
            }

            if ($Request->URI === '/connection-pressure-restore') {
               if ($connectionCap !== null) {
                  TCP_Server_CLI::$maxPendingBytes = $connectionCap;
                  $connectionCap = null;
               }

               return $Response->send('restored');
            }

            // @ Forms with files (8.11): what the handler got, and how many
            //   upload files this worker holds on disk
            if ($Request->URI === '/form') {
               $file = $Request->files['file'] ?? null;

               return $Response->send((string) json_encode([
                  'fields' => $Request->fields,
                  'file' => is_array($file) ? [$file['name'], $file['size'], sha1_file($file['tmp_name'])] : null,
                  'input' => strlen($Request->input),
                  'length' => $Request->Body->length,
               ]));
            }
            if ($Request->URI === '/form/limited') {
               return (new BodyParser(maxSize: 10_000))->process(
                  $Request, $Response, static fn (): Response => $Response->send('handled')
               );
            }
            if ($Request->URI === '/form/temporaries') {
               $held = 0;
               foreach (glob(Context::upload() . '*') ?: [] as $path) {
                  $held += is_file($path) ? 1 : 0;
               }

               return $Response->send((string) $held);
            }

            if ($Request->URI === '/h2-s4-large') {
               return $Response->upload('statics/h2-s4-large.bin', close: false);
            }

            if ($Request->URI === '/hints') {
               $Response->hint('</app.css>; rel=preload; as=style');
            }

            // @ 1xx as a final status must FAIL LOUD — after the throw the
            //   exchange still terminates as a normal 200 with END_STREAM
            if ($Request->URI === '/code-1xx') {
               try {
                  $Response->code(103);
               }
               catch (InvalidArgumentException) {
                  // ! Expected: informational codes never become final
               }

               return $Response->send('final');
            }

            if ($Request->URI === '/sse') {
               $SSE = $Response->SSE;
               $SSE->heartbeat = 0;

               $SSE->open();
               $SSE->send('h2', event: 'tick', id: '1');
               $SSE->close();

               return $Response;
            }

            // @ Backlog cap: a window-starved stream must be RST, not grow —
            //   the breached send() must report false and run Close once
            //   (13 MiB passes the 12 MiB a connection may hold)
            if ($Request->URI === '/sse-cap') {
               $SSE = $Response->SSE;
               $SSE->heartbeat = 0;

               $SSE->open(Close: static function () use (&$capHooks): void {
                  $capHooks++;
               });
               $capSent = $SSE->send(str_repeat('x', 13 * 1024 * 1024)) ? 'true' : 'false';

               return $Response;
            }

            if ($Request->URI === '/sse-cap-report') {
               return $Response->send("sent={$capSent};hooks={$capHooks}");
            }

            // @ Aggregate backlog: each event (7 MiB) fits the 12 MiB
            //   per-connection budget alone, but parked siblings count against it
            if ($Request->URI === '/sse-agg') {
               $SSE = $Response->SSE;
               $SSE->heartbeat = 0;

               $SSE->open();
               $SSE->send(str_repeat('a', 7 * 1024 * 1024));

               return $Response;
            }

            // @ Drain watchdog: a graceful close() with parked bytes must
            //   still be bounded in time — shrink the stall deadline so the
            //   spec observes the reset without the production 30s wait
            if ($Request->URI === '/sse-drain') {
               TCP_Server_CLI::$maxWriteWallTime = 1;

               $SSE = $Response->SSE;
               $SSE->heartbeat = 1; // 1s supervisor cadence

               $SSE->open();
               $SSE->send(str_repeat('d', 65536));
               $SSE->close(); // parked backlog → draining watchdog

               return $Response;
            }

            if ($Request->URI === '/sse-drain-restore') {
               TCP_Server_CLI::$maxWriteWallTime = 30;

               return $Response->send('restored');
            }

            // @ Stall-clock progress: a producer that keeps parking while
            //   the peer keeps draining must NOT be reset — and a fully
            //   drained backlog must never poison the next one with a
            //   stale stall timestamp. Heartbeat off: the spec counts
            //   exact event bytes per drain generation.
            if ($Request->URI === '/sse-repark') {
               TCP_Server_CLI::$maxWriteWallTime = 2;

               $SSE = $Response->SSE;
               $SSE->heartbeat = 0;

               $SSE->open(Tick: static function ($SSE): void {
                  $SSE->send(str_repeat('r', 32768));
               }, interval: 1);

               return $Response;
            }

            if ($Request->URI === '/sse-repark-restore') {
               TCP_Server_CLI::$maxWriteWallTime = 30;

               return $Response->send('restored');
            }

            // @ Teardown hook: stream stays open until the client resets it.
            //   The hook THROWS after stamping — protocol cleanup must
            //   complete anyway (contained at the SSE boundary)
            if ($Request->URI === '/sse-hold') {
               $SSE = $Response->SSE;
               $SSE->heartbeat = 0;

               $SSE->open(Close: static function () use (&$hooked, &$holdHooks): void {
                  $holdHooks++;
                  $hooked = 'closed';
                  throw new RuntimeException('close-hook-failure');
               });

               return $Response;
            }

            if ($Request->URI === '/sse-hook') {
               return $Response->send("{$hooked};count={$holdHooks}");
            }

            // @ ENC-12 over h2: a `Request\Events::Received` listener refuses
            //   `/received-refuse` (an application error → 500) and
            //   `/received-refuse-budget` (a budget `Refusal` → 503). Armed on
            //   demand — a Received listener puts every later request through
            //   its lifecycle, so the cases before 6.12 run without one — and
            //   the arming route picks the encoder that serves the requests
            //   after it (both carry the refusal), answering its class
            if ($Request->URI === '/received-arm/production' || $Request->URI === '/received-arm/testing') {
               if ($armed === false) {
                  $armed = true;
                  Emitter::$Instance->listen(
                     Request\Events::Received,
                     static function (Emission $Emission) use (&$Retained): void {
                        $Received = $Emission->payload[0] ?? null;
                        if ($Received instanceof Request === false) {
                           return;
                        }

                        // @ 8.6: keep the Request the gate refuses past its
                        //   stream, its credentials and cookies parsed first
                        if (str_starts_with($Received->URI, '/hygiene/refused')) {
                           $Received->identity = "{$Received->username}:{$Received->token}";
                           $Received->claims = ['sub' => 'refused'];
                           $Retained['refused'] = $Received;
                           $cookies = count($Received->cookies);
                           throw new RuntimeException("HTTP2 8.6: the Received gate refused the stream ({$cookies} cookies)");
                        }

                        if ($Received->URI === '/received-refuse') {
                           throw new RuntimeException('HTTP2 6.12: the Received gate refused the stream');
                        }
                        if ($Received->URI === '/received-refuse-budget') {
                           throw new Refusal(Bodies::REFUSAL);
                        }
                     }
                  );
               }

               HTTP_Server_CLI::$Encoder = $Request->URI === '/received-arm/production'
                  ? new Encoder_
                  : new Encoder_Testing;
               $Encoder = HTTP_Server_CLI::$Encoder;
               $class = $Encoder::class;

               return $Response->send("armed:{$class}");
            }

            // @ Head hygiene after the response (8.6): `/hygiene/retain/<name>`
            //   parses the credentials, cookies and query of its Request, keeps
            //   it past its stream and answers what it read; `/hygiene/report`
            //   — on another connection — answers what each kept Request reads
            //   now, then lets them go
            if (str_starts_with($Request->URI, '/hygiene/retain/')) {
               $name = strtok(substr($Request->URI, 16), '?');
               $Request->identity = "id-{$name}";
               $Request->claims = ['sub' => $name];
               $Retained[$name] = $Request;

               return $Response->send((string) json_encode([
                  'username' => $Request->username,
                  'token' => $Request->token,
                  'cookies' => $Request->cookies,
                  'query' => $Request->query
               ]));
            }

            if ($Request->URI === '/hygiene/report') {
               $Report = [];
               foreach ($Retained as $name => $Kept) {
                  $Report[$name] = [
                     'authorization' => $Kept->Header->get('authorization'),
                     'raw' => $Kept->raw,
                     'fields' => $Kept->Header->fields,
                     'cookies' => $Kept->cookies,
                     'URI' => $Kept->URI,
                     'query' => $Kept->query,
                     'token' => $Kept->token,
                     'username' => $Kept->username,
                     'password' => $Kept->password,
                     'identity' => $Kept->identity,
                     'claims' => $Kept->claims
                  ];
               }
               $Retained = [];

               return $Response->send((string) json_encode($Report));
            }

            // @ Timer park (8.9): the work sleeps on the loop's timers, so the
            //   streams it shares a connection with go on meanwhile
            if ($Request->URI === '/sleep/deferred') {
               return $Response->defer(static function (Response $Response): void {
                  $Response->sleep(0.3);

                  $Response->send('slept');
               });
            }
            // ! ... and its budget keeps running while it sleeps
            if ($Request->URI === '/sleep/budget') {
               return $Response->defer(static function (Response $Response): void {
                  $Response->sleep(5);

                  $Response->send('late');
               }, timeout: 0.3);
            }

            // @ Deferred interleave (8.7): the work parks, so the streams after
            //   this one are answered first, then answers what the live
            //   Request it captured reads now and what its own snapshot reads
            if (str_starts_with($Request->URI, '/hygiene/deferred')) {
               return $Response->defer(static function (Response $Response, Request $Snapshot) use ($Request): void {
                  Routes::park($Response, 0.3);

                  $Response->send((string) json_encode([
                     'live' => [
                        'URI' => $Request->URI,
                        'method' => $Request->method,
                        'stream' => $Request->stream,
                        'fields' => $Request->fields,
                        'header' => $Request->Header->fields,
                        'authorization' => $Request->Header->get('authorization'),
                        'token' => $Request->token,
                        'cookies' => $Request->cookies,
                        'query' => $Request->query
                     ],
                     'snapshot' => [
                        'URI' => $Snapshot->URI,
                        'stream' => $Snapshot->stream,
                        'fields' => $Snapshot->fields,
                        'tag' => $Snapshot->Header->get('x-tag'),
                        'token' => $Snapshot->token
                     ]
                  ]));
               });
            }

            // @ `$Request->raw` and the head it is built from (8.5), read
            //   before the body (`input`): `/raw-removed` first drops a field,
            //   as a middleware would; `/raw-capture` reads a deferred
            //   snapshot of the request instead
            if (str_starts_with($Request->URI, '/raw-')) {
               if ($Request->URI === '/raw-removed') {
                  $Request->Header->remove('x-drop');
               }
               $Read = $Request->URI === '/raw-capture' ? $Request->capture() : $Request;
               $report = json_encode([
                  'raw' => $Read->raw,
                  'unread' => $Read->Body->input === null,
                  'header' => $Read->Header->raw,
                  'length' => $Read->Header->length,
               ]);
               if ($Read !== $Request) {
                  $Read->clean();
               }

               return $Response->send((string) $report);
            }

            // # Phase 6 (v1.6.0): live streaming deferral routes (8.13)
            if ($Request->URI === '/phase6/metrics') {
               return $Response->JSON->send([
                  'transport' => Buffers::measure(Shares::Transport),
                  'inbound' => Buffers::measure(Shares::Inbound),
                  'streams' => Response::$streams,
               ]);
            }
            if (str_starts_with($Request->URI, '/phase6/relay-sse')) {
               $upPort = (int) ($Request->queries['up'] ?? 0);
               $mode = (string) ($Request->queries['mode'] ?? 'sse');
               $watermark = $mode === 'flood' ? 16_384 : 65_536;

               return $Response->defer(static function (Response $R) use ($upPort, $mode, $watermark): void {
                  $Upstream = $R->mount(new HTTPResource(
                     host: '127.0.0.1',
                     port: $upPort,
                     timeout: 15,
                     connectTimeout: 5,
                     enableHTTP2: false,
                  ), 'Phase6Up');
                  $R->SSE->heartbeat = 0;
                  $R->SSE->stream(static function (SSE $SSE) use ($Upstream, $mode): void {
                     $Decoder = new ClientSSE;
                     $Upstream->on(
                        RequestEvents::Receive,
                        static function (string $chunk, ClientResponse $Up) use ($SSE, $Decoder, $Upstream): null|false {
                           foreach ($Decoder->feed($chunk) as $Event) {
                              if ($SSE->send($Event->data, event: $Event->event, id: $Event->id) === false) {
                                 $Upstream->cancel($Up);

                                 return false;
                              }
                           }

                           return null;
                        }
                     )->request(
                        method: 'GET',
                        URI: $mode === 'flood' ? '/upstream/flood' : '/upstream/sse'
                     );
                  }, watermark: $watermark);
               });
            }
            if (str_starts_with($Request->URI, '/phase6/relay-ndjson')) {
               $upPort = (int) ($Request->queries['up'] ?? 0);

               return $Response->defer(static function (Response $R) use ($upPort): void {
                  $Upstream = $R->mount(new HTTPResource(
                     host: '127.0.0.1',
                     port: $upPort,
                     timeout: 15,
                     connectTimeout: 5,
                     enableHTTP2: false,
                  ), 'Phase6Up');
                  $Stream = $R->Stream->open(Stream::NDJSON);
                  if ($Stream->closed) {
                     return;
                  }
                  $buf = '';
                  $count = 0;
                  $Upstream->on(
                     RequestEvents::Receive,
                     static function (string $chunk) use ($Stream, &$buf, &$count): null|false {
                        $buf .= $chunk;
                        while (($nl = strpos($buf, "\n")) !== false) {
                           $line = substr($buf, 0, $nl);
                           $buf = substr($buf, $nl + 1);
                           if ($line !== '') {
                              $row = json_decode($line, true);
                              if (is_array($row)) {
                                 $row['relayed'] = true;
                                 $count++;
                                 if ($Stream->emit($row) === false) {
                                    return false;
                                 }
                              }
                           }
                        }

                        return null;
                     }
                  )->request(
                     method: 'GET',
                     URI: '/upstream/ndjson'
                  );
                  $Stream->close(['x-relayed' => (string) $count]);
               });
            }
            if (str_starts_with($Request->URI, '/phase6/rsrc21-report')) {
               $report = $rsrc21Closed;
               $rsrc21Closed = [];
               return $Response->JSON->send($report);
            }
            if (str_starts_with($Request->URI, '/phase6/rsrc21')) {
               $tag = (string) ($Request->queries['tag'] ?? '');
               $ticks = 0;
               $SSE = $Response->SSE;
               $SSE->heartbeat = 0;
               $SSE->open(
                  Tick: static function (SSE $S) use (&$ticks): void {
                     $ticks++;
                     $Cur = WPI->Request;
                     $S->send([
                        'tick' => $ticks,
                        'URI' => $Cur->URI,
                        'auth' => $Cur->headers['authorization'] ?? '',
                        'cookie' => $Cur->Cookies->get('who'),
                     ]);
                     if ($ticks >= 2) {
                        $S->close();
                     }
                  },
                  interval: 0.15,
                  Close: static function () use (&$rsrc21Closed, $tag): void {
                     $Cur = WPI->Request;
                     $rsrc21Closed[$tag] = [
                        'URI' => $Cur->URI,
                        'auth' => $Cur->headers['authorization'] ?? '',
                        'cookie' => $Cur->Cookies->get('who'),
                     ];
                  }
               );

               return $Response;
            }
            if ($Request->URI === '/phase6/throw-mid') {
               return $Response->defer(static function (Response $R): void {
                  $S = $R->Stream->open('text/plain');
                  $S->write('before-boom');
                  throw new RuntimeException('live-post-head-boom');
               });
            }

            // # Phase 6b (v1.7.0): H2-1 dynamic sync check, buffered trailers (D6), Compression gRPC bypass
            if ($Request->URI === '/phase6b/echo-header') {
               $val = (string) ($Request->Header->get('x-h21-sync') ?? 'missing');

               return $Response->send("x-h21-sync={$val}");
            }
            if ($Request->URI === '/phase6b/grpc-unary') {
               $Response->Header->set('Content-Type', 'application/grpc');
               $Response->trailers = ['grpc-status' => '0'];

               return $Response->send("\x00\x00\x00\x00\x02\x08\x2a");
            }
            if ($Request->URI === '/phase6b/grpc-trailers-only') {
               $Response->Header->set('Content-Type', 'application/grpc');
               $Response->trailers = ['grpc-status' => '12', 'grpc-message' => 'unimplemented'];

               return $Response->send('');
            }
            if ($Request->URI === '/phase6b/grpc-starved') {
               $Response->Header->set('Content-Type', 'application/grpc');
               $Response->trailers = ['grpc-status' => '0'];

               return $Response->send(str_repeat('S', 48));
            }
            if ($Request->URI === '/phase6b/grpc-compressed') {
               return (new Compression(minSize: 128))->process(
                  $Request,
                  $Response,
                  static function (Request $Req, Response $Res): Response {
                     $Res->Header->set('Content-Type', 'application/grpc+proto');

                     return $Res->send(str_repeat('P', 2_048));
                  }
               );
            }

            return $Response->send("method={$Request->method};uri={$Request->URI};protocol={$Request->protocol};body={$Request->input}");
            });
         }
      );
      // ! These specs exercise the real dispatch pipeline, not the
      //   index-based test harness — swap `Encoder_Testing` (installed by
      //   Modes::Test) for the canonical `Encoder_` before the worker forks.
      HTTP_Server_CLI::$Encoder = new Encoder_;

      $HTTP_Server_CLI->start();
      // @ Let the forked worker bind before the client specs connect.
      usleep(400000);

      // @ Run the self-contained client specs against the live server.
      try {
         $Suite->autoboot(__DIR__);
         $Suite->autoinstance(true);
         $Suite->summarize();
      }
      finally {
         // @ Teardown: terminate workers and release the state lock so the next
         //   suite in the same master process can bind/lock cleanly.
         $HTTP_Server_CLI->Process->stopping = true;
         $HTTP_Server_CLI->Process->Children->terminate();
         $HTTP_Server_CLI->Process->State->clean();
         if (is_file($largeFile)) {
            unlink($largeFile);
         }
      }

      return true;
   },
   autoReport: true,
   suiteName: __NAMESPACE__,
   exitOnFailure: false,
   // * Data
   tests: [
      '1.1-preface_settings',
      '1.2-malformed',
      '1.3-protocol_errors',
      '2.1-requests',
      '2.2-multiplex',
      '2.3-validation',
      '3.1-curl',
      '4.1-hardening',
      '4.2-compliance',
      '4.3-file_streaming',
      '4.4-feeding_contract',
      '5.1-throughput',
      '5.2-h2spec',
      '6.1-sse_stream',
      '6.2-early_hints',
      '6.3-health',
      '6.4-sse_backpressure_cap',
      '6.5-sse_rst_close_hook',
      '6.6-sse_aggregate_backlog_cap',
      '6.7-sse_head_method',
      '6.8-sse_drain_deadline',
      '6.9-sse_stall_progress',
      '6.10-code_1xx_rejected',
      '6.11-json_refusal_stream',
      // # 1.0.x (ENC-12): a throwing Received listener refuses its h2 stream alone, never the connection
      '6.12-received_refusal_stream',
      // # 1.4.0: the deferring mode of Authentication — two streams, two
      //   identities, each resolved on its own snapshot while the other waits;
      //   a refused token (401) and a lookup past the bound (503) answer on
      //   their own streams, their siblings unaffected
      '6.13-authentication_mode_streams',
      // # 1.5.0: send-side flow control and DATA framing — connection and
      //   stream windows debited exactly (boundary, negative windows), DATA
      //   split at the peer frame size and the per-callback batch; the
      //   encoder alone owns content-length/transfer-encoding over h2; and a
      //   small body refused its buffer reservation under worker or
      //   connection pressure resets its own stream only
      '7.1-connection_window_debit',
      '7.2-window_boundary',
      '7.3-negative_stream_window',
      '7.4-data_framing',
      '7.5-framing_headers_owned',
      '7.6-pressure_refusal_stream',
      '7.7-connection_pressure_refusal_stream',
      // # 1.5.0: an undecodable header block (bad Huffman, bad integer, unknown
      //   index) is a connection error: GOAWAY(COMPRESSION_ERROR), then close
      '8.1-hpack_compression_errors',
      // # 1.5.0: the wire order of one read — control frames, an interim 103
      //   and a connection error's GOAWAY keep their place among the stream
      //   responses of the same read
      '8.2-gathered_streams_wire_order',
      '8.3-early_hints_in_batch',
      '8.4-goaway_after_answered',
      // # 1.4.13: an HTTP/2 head keeps no raw block — `Header->raw` is `''`
      //   and `Request->raw` is built from the current fields on read
      '8.5-request_raw_head',
      // # 1.4.13: an answered stream's Request keeps no head — a Request kept
      //   past its stream reads no credentials, cookies, fields or URI, and
      //   a deferral's captured live Request reads none of a later stream's
      '8.6-retained_request_head',
      '8.7-deferred_interleave_head',
      '8.8-decompression_middleware',
      // # 1.5.0: Response::sleep() parks deferred work on the loop's timers,
      //   multiplexed across the streams of one connection
      '8.9-deferred_sleep_multiplex',
      // # 1.5.0 (OL-POLL-1): HTTP/2 DATA upload bursts > 64 KiB under edge-triggered Poll
      '8.10-edge_upload_burst',
      // # 1.5.7: a form with files over HTTP/2 is parsed as over HTTP/1.1
      '8.11-multipart_form',
      // # 1.6.0 (Phase 5): HTTP/2 server streaming (early 401 + 100x zero-churn, full-duplex + trailers, sibling isolation, BodyParser, DEC-5)
      '8.12-server_streaming',
      // # 1.6.0 (Phase 6): live streaming deferral relay, backpressure, RSRC-21 & single-head guarantee
      '8.13-streaming_deferral',
      // # 1.7.0 (Phase 6b): H2-1 431 multiplexing, DEC-18 late trailers, buffered trailers (D6), Stream::end() Trailers-Only, gRPC middleware rules
      '8.14-phase6b_trailers_and_compliance',
   ]
);
