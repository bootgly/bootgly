<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\RPC_Client_CLI\tests;


use const BOOTGLY_ROOT_DIR;
use function bin2hex;
use function count;
use function define;
use function defined;
use function fclose;
use function hrtime;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function microtime;
use function sha1;
use function stream_socket_client;
use function strlen;
use function usleep;
use Generator;
use LogicException;

use const Bootgly\WPI;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Suite;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\RPC\GRPC\Calls;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Health;
use Bootgly\API\RPC\GRPC\Health\CheckResponse\Statuses;
use Bootgly\API\RPC\GRPC\Metadata;
use Bootgly\API\RPC\GRPC\Service;
use Bootgly\API\RPC\GRPC\Status;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Events as ClientRequestEvents;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response as ClientResponse;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs\Listener;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\HTTP as ResponseHTTP;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Context;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Reader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Writer;
use Bootgly\WPI\Nodes\RPC_Client_CLI;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\ChunkRequest;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\ChunkSummary;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\EchoReply;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\EchoRequest;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\Harness;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\SumReply;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\SumRequest;


require_once __DIR__ . '/fixtures.php';


return new Suite(
   // * Config
   autoBoot: function (Suite|null $Suite = null): true {
      Display::show(Display::NONE);

      $savedContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : [];
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $oldDecoders = TCP_Server_CLI::$Decoders;
      $OldProtocols = TCP_Server_CLI::$Protocols;
      $oldListenerProtocols = TCP_Server_CLI::$ListenerProtocols;
      $OldHTTPProtocols = HTTP_Server_CLI::$protocols;
      $oldModes = HTTP_Server_CLI::$modes;
      $oldHTTP2 = HTTP_Server_CLI::$enableHTTP2;
      $oldHealth = HTTP_Server_CLI::$health;
      $oldHealths = HTTP_Server_CLI::$healths;
      $oldPorts = HTTP_Server_CLI::$ports;
      $OldEncoder = HTTP_Server_CLI::$Encoder ?? null;

      if (defined('BOOTGLY_PROJECT') === false) {
         $projectFile = BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/fixtures/demo_project.php';
         $TestProject = require $projectFile;
         define('BOOTGLY_PROJECT', $TestProject);
      }

      $TLS = [
         'local_cert' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem',
         'local_pk' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem',
         'verify_peer' => false,
      ];

      // @ Boot ONE HTTP_Server_CLI (1 worker for deterministic metrics & Health state)
      //   8120: Protocols::Auto (cleartext h2c gRPC + HTTP/1.1 REST/defer endpoints)
      //   8121: Protocols::Auto + TLS (ALPN h2 gRPC)
      $HTTP_Server_CLI = new HTTP_Server_CLI(Mode: Modes::Test);
      $HTTP_Server_CLI->configure(new Configs(
         host: '127.0.0.1',
         port: Harness::PORT_H2C,
         workers: 1,
         protocols: Protocols::Auto,
         health: '/health',
         Listeners: [
            new Listener(
               port: Harness::PORT_TLS,
               secure: $TLS,
               protocols: Protocols::Auto,
            ),
         ],
      ));

      $Health = new Health(Statuses::Serving);
      $Health->set('app.Down', Statuses::NotServing);

      $stats = [
         'slowStarted' => 0,
         'slowCancelled' => 0,
         'slowCompleted' => 0,
         'deferCancelStarted' => 0,
         'deferCancelCleaned' => 0,
         'deferEvictOpenStarted' => 0,
         'deferEvictOpenCleaned' => 0,
         'deferPreStarted' => 0,
         'deferPreCleaned' => 0,
         'deferSettledClean' => 0,
         'batches' => [],
      ];

      $Service = new Service('rpc.TestService');

      // # 1-param unary (D6 zero-Fiber fast path)
      $Service->bind(
         name: 'GetSum',
         Call: Calls::Unary,
         request: SumRequest::class,
         response: SumReply::class,
         Handler: static function (SumRequest $Request): SumReply {
            $Reply = new SumReply;
            $Reply->result = $Request->a + $Request->b;

            return $Reply;
         },
      );

      // # Unary echoing multi-value ASCII & -bin metadata, auth token, and optional gzip
      $Service->bind(
         name: 'EchoMeta',
         Call: Calls::Unary,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (EchoRequest $Request, Context $Context): EchoReply {
            $tags = $Context->Metadata->list('x-tag');
            $bins = $Context->Metadata->list('x-data-bin');
            $auth = $Context->Metadata->get('authorization') ?? '';
            $numAscii = $Context->Metadata->get('123');
            $numBinRaw = $Context->Metadata->get('456-bin');

            if ($Context->Metadata->get('x-want-gzip') === '1') {
               $Context->compress = true;
            }

            $Context->Headers->add('x-init', 'first');
            $Context->Headers->add('x-init', 'second');
            $Context->Headers->add('x-init-bin', "\x00\x01\xFE\xFF");
            $Context->Headers->add('x-init-bin', "\xDE\xAD\xBE\xEF");

            $Context->Trailers->add('x-trail', 'alpha');
            $Context->Trailers->add('x-trail', 'beta');
            $Context->Trailers->add('x-trail-bin', "\xAA\xBB\xCC");
            $Context->Trailers->add('x-trail-bin', "\x11\x22\x33");

            $Reply = new EchoReply;
            $Reply->text = (string) json_encode([
               'text' => $Request->text,
               'tags' => $tags,
               'bins' => [
                  count($bins),
                  $bins[0] ?? '' ? bin2hex($bins[0]) : '',
                  $bins[1] ?? '' ? bin2hex($bins[1]) : '',
               ],
               'auth' => $auth,
               'num' => $numAscii,
               'numBin' => $numBinRaw !== null ? bin2hex($numBinRaw) : null,
            ]);
            $Reply->index = $Request->count;

            return $Reply;
         },
      );

      // # Server-streaming (optional delay, optional gzip, optional trailing error)
      $Service->bind(
         name: 'ServerStream',
         Call: Calls::ServerStream,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (EchoRequest $Request, Writer $Writer, Context $Context): void {
            $gzip = $Context->Metadata->get('x-want-gzip') === '1';
            $Context->compress = $gzip;
            $Context->Headers->set('x-stream-kind', 'server');
            $Context->Trailers->set('x-stream-count', (string) $Request->count);

            for ($i = 1; $i <= $Request->count; $i++) {
               if ($Request->delay > 0) {
                  WPI->Response->sleep($Request->delay / 1000.0);
               }
               if ($Context->cancelled) {
                  return;
               }
               $Item = new EchoReply;
               $Item->text = "{$Request->text}#{$i}";
               $Item->index = $i;
               if ($Writer->send($Item, compress: $gzip) === false) {
                  return;
               }
            }

            if ($Request->errorCode !== 0) {
               $Code = Codes::tryFrom($Request->errorCode) ?? Codes::Internal;
               $Trailers = (new Metadata)->set('x-err-phase', 'after-items');
               throw new Status($Code, "stream-error-{$Code->name}", $Trailers);
            }
         },
      );

      // # Client-streaming (supports early :status 200 Trailers-Only abort without waiting for EOF)
      $Service->bind(
         name: 'ClientStream',
         Call: Calls::ClientStream,
         request: ChunkRequest::class,
         response: ChunkSummary::class,
         Handler: static function (Reader $Reader, Context $Context): ChunkSummary {
            $early = $Context->Metadata->get('x-early-error') ?? '';
            if ($early === 'immediate') {
               $Trailers = (new Metadata)
                  ->set('x-early', 'immediate')
                  ->set('x-early-bin', "\xCA\xFE");
               throw new Status(Codes::PermissionDenied, 'early-reject-immediate', $Trailers);
            }

            $count = 0;
            $bytes = 0;
            $acc = '';
            while (($Chunk = $Reader->receive()) !== null) {
               $count++;
               $bytes += strlen($Chunk->data);
               $acc .= "{$Chunk->seq}:{$Chunk->data}|";

               if ($early === 'after-first') {
                  $Trailers = (new Metadata)->set('x-early', 'after-first');
                  throw new Status(Codes::InvalidArgument, 'early-reject-after-first', $Trailers);
               }
            }

            $Context->Headers->set('x-client-stream', 'ok');
            $Context->Trailers->set('x-chunks', (string) $count);

            $Summary = new ChunkSummary;
            $Summary->count = $count;
            $Summary->bytes = $bytes;
            $Summary->digest = sha1($acc);

            return $Summary;
         },
      );

      // # Bidirectional-streaming (ping-pong echo with optional per-message gzip)
      $Service->bind(
         name: 'BidiStream',
         Call: Calls::BidiStream,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (Reader $Reader, Writer $Writer, Context $Context): void {
            $gzip = $Context->Metadata->get('x-want-gzip') === '1';
            $Context->compress = $gzip;
            $Context->Headers->set('x-bidi', 'ready');
            $seq = 0;
            while (($Msg = $Reader->receive()) !== null) {
               $seq++;
               $Reply = new EchoReply;
               $Reply->text = "pong:{$Msg->text}";
               $Reply->index = $seq;
               if ($Writer->send($Reply, compress: $gzip) === false) {
                  return;
               }
            }
            $Context->Trailers->set('x-bidi-total', (string) $seq);
         },
      );

      // # SlowUnary for deadline & cancellation isolation tests
      $Service->bind(
         name: 'SlowUnary',
         Call: Calls::Unary,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (EchoRequest $Request, Context $Context) use (&$stats): EchoReply {
            $stats['slowStarted']++;
            $steps = (int) (($Request->delay > 0 ? $Request->delay : 200) / 20);
            $finished = false;
            try {
               for ($i = 0; $i < $steps; $i++) {
                  if ($Context->cancelled) {
                     throw new Status(Codes::Cancelled, 'server-observed-cancel');
                  }
                  WPI->Response->sleep(0.02);
               }
               if ($Context->cancelled) {
                  throw new Status(Codes::Cancelled, 'server-observed-cancel');
               }
               $finished = true;
               $stats['slowCompleted']++;
               $Reply = new EchoReply;
               $Reply->text = "done:{$Request->text}";
               $Reply->index = $Request->count;

               return $Reply;
            }
            finally {
               if ($finished === false && $Context->cancelled) {
                  $stats['slowCancelled']++;
               }
            }
         },
      );

      // # ErrorUnary returning requested canonical code + ASCII & -bin error trailers
      $Service->bind(
         name: 'ErrorUnary',
         Call: Calls::Unary,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (EchoRequest $Request): EchoReply {
            $Code = Codes::tryFrom($Request->errorCode) ?? Codes::Unknown;
            $Trailers = (new Metadata)
               ->add('x-err-tag', 'one')
               ->add('x-err-tag', 'two')
               ->add('x-err-bin', "\x00\xFF\x10");

            throw new Status($Code, $Request->text, $Trailers);
         },
      );

      // # ConnInfo for proving multiplexed calls share 1 single TCP/TLS HTTP/2 connection
      $Service->bind(
         name: 'ConnInfo',
         Call: Calls::Unary,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (EchoRequest $Request, Context $Context) use (&$stats): EchoReply {
            if ($Request->delay > 0) {
               WPI->Response->sleep($Request->delay / 1000.0);
            }
            $batch = $Context->Metadata->get('x-batch-id') ?? 'default';
            $connId = $Context->Request->port;
            if (isSet($stats['batches'][$batch]) === false) {
               $stats['batches'][$batch] = [];
            }
            $stats['batches'][$batch][$connId] = true;

            $Reply = new EchoReply;
            $Reply->text = $Request->text;
            $Reply->index = $connId;

            return $Reply;
         },
      );

      $GRPC = (new GRPC($Service))->monitor($Health);

      $HTTP_Server_CLI->on(
         Events::RequestReceived,
         static function (Request $Request, Response $Response, Router $Router) use ($GRPC, $Health, &$stats): Generator {
            // # Control routes
            yield $Router->route('/test/metrics', static function (Request $Request, Response $Response) use (&$stats): Response {
               $batchCounts = [];
               foreach ($stats['batches'] as $k => $ports) {
                  $batchCounts[$k] = count($ports);
               }
               $Response->code(200);
               $Response->Header->own('Content-Type', 'application/json');
               $Response->Body->raw = (string) json_encode([
                  'slowStarted' => $stats['slowStarted'],
                  'slowCancelled' => $stats['slowCancelled'],
                  'slowCompleted' => $stats['slowCompleted'],
                  'deferCancelStarted' => $stats['deferCancelStarted'],
                  'deferCancelCleaned' => $stats['deferCancelCleaned'],
                  'deferEvictOpenStarted' => $stats['deferEvictOpenStarted'],
                  'deferEvictOpenCleaned' => $stats['deferEvictOpenCleaned'],
                  'deferPreStarted' => $stats['deferPreStarted'],
                  'deferPreCleaned' => $stats['deferPreCleaned'],
                  'deferSettledClean' => $stats['deferSettledClean'],
                  'batches' => $batchCounts,
               ]);

               return $Response;
            }, methods: ['GET']);

            yield $Router->route('/test/reset', static function (Request $Request, Response $Response) use (&$stats): Response {
               $stats['slowStarted'] = 0;
               $stats['slowCancelled'] = 0;
               $stats['slowCompleted'] = 0;
               $stats['deferCancelStarted'] = 0;
               $stats['deferCancelCleaned'] = 0;
               $stats['deferEvictOpenStarted'] = 0;
               $stats['deferEvictOpenCleaned'] = 0;
               $stats['deferPreStarted'] = 0;
               $stats['deferPreCleaned'] = 0;
               $stats['deferSettledClean'] = 0;
               $stats['batches'] = [];
               $Response->code(200);
               $Response->Header->own('Content-Type', 'application/json');
               $Response->Body->raw = '{"ok":true}';

               return $Response;
            }, methods: ['POST']);

            yield $Router->route('/test/health', static function (Request $Request, Response $Response) use ($Health): Response {
               $payload = json_decode($Request->Body->raw, true);
               if (is_array($payload)) {
                  $service = is_string($payload['service'] ?? null) ? $payload['service'] : '';
                  $status = $payload['status'] ?? null;
                  if ($status === 'clear') {
                     $Health->clear($service);
                  }
                  else if (is_int($status)) {
                     $Case = Statuses::tryFrom($status);
                     if ($Case !== null && $Case !== Statuses::ServiceUnknown) {
                        $Health->set($service, $Case);
                     }
                  }
               }
               $Response->code(200);
               $Response->Header->own('Content-Type', 'application/json');
               $Response->Body->raw = '{"ok":true}';

               return $Response;
            }, methods: ['POST']);

            // # defer() integration routes calling upstream gRPC via RPC_Client_CLI(..., Response: $Response)
            yield $Router->route('/defer/unary', static function (Request $Request, Response $Response): Response {
               $Response->defer(static function (Response $Response): void {
                  $Client = new RPC_Client_CLI(Harness::URL_H2C, Response: $Response);
                  $Req = new SumRequest;
                  $Req->a = 19;
                  $Req->b = 23;
                  $Reply = $Client->call('/rpc.TestService/GetSum', $Req, SumReply::class);
                  $Response->JSON->send(['result' => $Reply->Message->result, 'code' => $Reply->Status->Code->value]);
               });

               return $Response;
            }, methods: ['GET']);

            yield $Router->route('/defer/server-stream', static function (Request $Request, Response $Response): Response {
               $Response->defer(static function (Response $Response): void {
                  $Client = new RPC_Client_CLI(Harness::URL_H2C, Response: $Response);
                  $Req = new EchoRequest;
                  $Req->text = 'srv';
                  $Req->count = 4;
                  $Stream = $Client->open('/rpc.TestService/ServerStream', EchoReply::class, $Req);
                  $items = [];
                  while (($Msg = $Stream->receive()) !== null) {
                     $items[] = $Msg->text;
                  }
                  $Response->JSON->send([
                     'items' => $items,
                     'head' => $Stream->Headers->get('x-stream-kind'),
                     'trail' => $Stream->Trailers->get('x-stream-count'),
                  ]);
               });

               return $Response;
            }, methods: ['GET']);

            yield $Router->route('/defer/bidi', static function (Request $Request, Response $Response): Response {
               $Response->defer(static function (Response $Response): void {
                  $Client = new RPC_Client_CLI(Harness::URL_H2C, Response: $Response);
                  $Stream = $Client->open('/rpc.TestService/BidiStream', EchoReply::class);
                  $out = [];
                  foreach (['one', 'two', 'three'] as $word) {
                     $Msg = new EchoRequest;
                     $Msg->text = $word;
                     $Stream->send($Msg);
                     $Got = $Stream->receive();
                     $out[] = $Got?->text;
                  }
                  $Stream->finish();
                  $eof = $Stream->receive() === null;
                  $Response->JSON->send([
                     'out' => $out,
                     'eof' => $eof,
                     'trail' => $Stream->Trailers->get('x-bidi-total'),
                  ]);
               });

               return $Response;
            }, methods: ['GET']);

            yield $Router->route('/defer/multiplex', static function (Request $Request, Response $Response): Response {
               $Response->defer(static function (Response $Response): void {
                  $Client = new RPC_Client_CLI(Harness::URL_H2C, Response: $Response);
                  $Streams = [];
                  $Meta = (new Metadata)->set('x-batch-id', 'defer-mpx');
                  for ($i = 0; $i < 10; $i++) {
                     $Req = new EchoRequest;
                     $Req->text = "m{$i}";
                     $Req->delay = 30;
                     $Streams[$i] = $Client->open('/rpc.TestService/ConnInfo', EchoReply::class, $Req, $Meta);
                  }
                  $ports = [];
                  $texts = [];
                  foreach ($Streams as $i => $Stream) {
                     $Reply = $Stream->wait();
                     $texts[] = $Reply->Message->text;
                     $ports[$Reply->Message->index] = true;
                  }
                  $Response->JSON->send([
                     'count' => count($texts),
                     'uniquePorts' => count($ports),
                  ]);
               });

               return $Response;
            }, methods: ['GET']);

            yield $Router->route('/defer/cancel', static function (Request $Request, Response $Response) use (&$stats): Response {
               $Response->defer(static function (Response $Response) use (&$stats): void {
                  $stats['deferCancelStarted']++;
                  try {
                     $Client = new RPC_Client_CLI(Harness::URL_H2C, timeout: 15, Response: $Response);
                     $Req = new EchoRequest;
                     $Req->text = 'slow';
                     $Req->delay = 10000;
                     $Reply = $Client->call('/rpc.TestService/SlowUnary', $Req, EchoReply::class);
                     $Response->JSON->send(['done' => $Reply->Message->text]);
                  }
                  finally {
                     $stats['deferCancelCleaned']++;
                  }
               });

               return $Response;
            }, methods: ['GET']);

            yield $Router->route('/defer/no-response', static function (Request $Request, Response $Response): Response {
               $Response->defer(static function (Response $Response): void {
                  $threw = false;
                  try {
                     new RPC_Client_CLI(Harness::URL_H2C);
                  }
                  catch (LogicException) {
                     $threw = true;
                  }
                  $Response->JSON->send(['logicException' => $threw]);
               });

               return $Response;
            }, methods: ['GET']);

            yield $Router->route('/defer/evict-open', static function (Request $Request, Response $Response) use (&$stats): Response {
               $Response->defer(static function (Response $Response) use (&$stats): void {
                  $stats['deferEvictOpenStarted']++;
                  $Client = new RPC_Client_CLI(Harness::URL_H2C, timeout: 15, Response: $Response);
                  $Stream = null;
                  try {
                     $Req = new EchoRequest;
                     $Req->text = 'evict-open';
                     $Req->delay = 10000;
                     $Stream = $Client->open('/rpc.TestService/SlowUnary', EchoReply::class, $Req);
                     $Reply = $Stream->wait();
                     $Response->JSON->send(['done' => $Reply->Message->text]);
                  }
                  finally {
                     // Also exercise R1-08: cancel() & close() in settled/evicted defer finally must never throw LogicException
                     $Stream?->cancel();
                     $Client->close();
                     $stats['deferEvictOpenCleaned']++;
                     $stats['deferSettledClean']++;
                  }
               });

               return $Response;
            }, methods: ['GET']);

            yield $Router->route('/defer/timeout', static function (Request $Request, Response $Response): Response {
               $Response->defer(static function (Response $Response): void {
                  $Client = new RPC_Client_CLI(Harness::URL_H2C, timeout: 10, Response: $Response);
                  $Req = new EchoRequest;
                  $Req->text = 'slow-to';
                  $Req->delay = 1500;
                  $code = -1;
                  try {
                     $Client->open('/rpc.TestService/SlowUnary', EchoReply::class, $Req, timeout: 0.08)->wait();
                  }
                  catch (Status $Status) {
                     $code = $Status->Code->value;
                  }
                  $Client->close();
                  $Response->JSON->send(['code' => $code]);
               });

               return $Response;
            }, methods: ['GET']);

            yield $Router->route('/defer/client-stream', static function (Request $Request, Response $Response): Response {
               $Response->defer(static function (Response $Response): void {
                  $Client = new RPC_Client_CLI(Harness::URL_H2C, Response: $Response);
                  $Stream = $Client->open('/rpc.TestService/ClientStream', ChunkSummary::class);
                  foreach (['d1', 'd2', 'd3'] as $i => $d) {
                     $Chunk = new ChunkRequest;
                     $Chunk->data = $d;
                     $Chunk->seq = $i + 1;
                     $Stream->send($Chunk);
                  }
                  $Reply = $Stream->wait();
                  $Client->close();
                  $Response->JSON->send([
                     'count' => $Reply->Message->count,
                     'bytes' => $Reply->Message->bytes,
                     'trail' => $Reply->Trailers->get('x-chunks'),
                  ]);
               });

               return $Response;
            }, methods: ['GET']);

            yield $Router->route('/defer/constructed-before', static function (Request $Request, Response $Response) use (&$stats): Response {
               // R1-08: construct BEFORE $Response->defer(...) so lazy Cancellation observer attaches inside defer()
               $Client = new RPC_Client_CLI(Harness::URL_H2C, timeout: 15, Response: $Response);
               $Response->defer(static function (Response $Response) use ($Client, &$stats): void {
                  $stats['deferPreStarted']++;
                  try {
                     $Req = new EchoRequest;
                     $Req->text = 'pre-constructed';
                     $Req->delay = 10000;
                     $Reply = $Client->call('/rpc.TestService/SlowUnary', $Req, EchoReply::class);
                     $Response->JSON->send(['done' => $Reply->Message->text]);
                  }
                  finally {
                     $Client->close();
                     $stats['deferPreCleaned']++;
                  }
               });

               return $Response;
            }, methods: ['GET']);

            yield $Router->route('/defer/http-resource-guards', static function (Request $Request, Response $Response): Response {
               // Calling step(), push(), credit() on HTTP resource OUTSIDE defer() must throw LogicException
               $HTTP = new ResponseHTTP(host: '127.0.0.1', port: Harness::PORT_H2C, enableHTTP2: true);
               $Response->mount($HTTP);
               $FakeRes = new ClientResponse;
               $outsideStep = false;
               try {
                  $HTTP->step();
               }
               catch (LogicException) {
                  $outsideStep = true;
               }
               $outsidePush = false;
               try {
                  $HTTP->push($FakeRes);
               }
               catch (LogicException) {
                  $outsidePush = true;
               }
               $outsideCredit = false;
               try {
                  $HTTP->credit($FakeRes, 1);
               }
               catch (LogicException) {
                  $outsideCredit = true;
               }

               $Response->defer(static function (Response $Response) use ($HTTP, $outsideStep, $outsidePush, $outsideCredit): void {
                  // Re-entrant HTTP::step() inside $Sink must throw LogicException
                  $reentrantThrew = false;
                  $HTTP->Client->batch();
                  $HTTP->Client->on(
                     ClientRequestEvents::Receive,
                     static function (string $chunk) use ($HTTP, &$reentrantThrew): bool {
                        try {
                           $HTTP->step();
                        }
                        catch (LogicException) {
                           $reentrantThrew = true;
                        }
                        return true;
                     }
                  );
                  $HTTP->request('GET', '/health');
                  $HTTP->step(deadlineNs: (int) hrtime(true) + 3_000_000_000);
                  $Response->JSON->send([
                     'outsideStep' => $outsideStep,
                     'outsidePush' => $outsidePush,
                     'outsideCredit' => $outsideCredit,
                     'reentrantThrew' => $reentrantThrew,
                  ]);
               });

               return $Response;
            }, methods: ['GET']);

            // # Export all gRPC routes (preserving zero-Fiber D6 buffered fast path on Unary)
            foreach ($GRPC->export(fallback: true) as $entry) {
               yield $Router->route(...$entry);
            }
         }
      );

      HTTP_Server_CLI::$Encoder = new Encoder_;
      $HTTP_Server_CLI->start();

      // @ Poll readiness on both listeners instead of a blind fixed sleep
      $deadline = microtime(true) + 5.0;
      $ready = false;
      while (microtime(true) < $deadline) {
         $s1 = @stream_socket_client('tcp://127.0.0.1:' . Harness::PORT_H2C, $e1, $m1, 0.2);
         $s2 = @stream_socket_client('tcp://127.0.0.1:' . Harness::PORT_TLS, $e2, $m2, 0.2);
         if ($s1 !== false && $s2 !== false) {
            fclose($s1);
            fclose($s2);
            $ready = true;
            break;
         }
         if ($s1 !== false) {
            fclose($s1);
         }
         if ($s2 !== false) {
            fclose($s2);
         }
         usleep(25_000);
      }

      try {
         if ($ready === false) {
            usleep(200_000);
         }
         $Suite->autoboot(__DIR__);
         $Suite->autoinstance(true);
         $Suite->summarize();
      }
      finally {
         $HTTP_Server_CLI->Process->stopping = true;
         $HTTP_Server_CLI->Process->Children->terminate();
         $HTTP_Server_CLI->Process->State->clean();

         TCP_Server_CLI::$context = $savedContext;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $oldDecoders;
         TCP_Server_CLI::$Protocols = $OldProtocols;
         TCP_Server_CLI::$ListenerProtocols = $oldListenerProtocols;
         HTTP_Server_CLI::$protocols = $OldHTTPProtocols;
         HTTP_Server_CLI::$modes = $oldModes;
         HTTP_Server_CLI::$enableHTTP2 = $oldHTTP2;
         HTTP_Server_CLI::$health = $oldHealth;
         HTTP_Server_CLI::$healths = $oldHealths;
         HTTP_Server_CLI::$ports = $oldPorts;
         if ($OldEncoder !== null) {
            HTTP_Server_CLI::$Encoder = $OldEncoder;
         }
      }

      return true;
   },
   autoReport: true,
   suiteName: __NAMESPACE__,
   exitOnFailure: false,
   // * Data
   tests: [
      '1.1-unary_and_streaming_h2c',
      '1.2-tls_multiplex_deadlines_cancel',
      '1.3-defer_integration',
      '1.4-validation_errors_and_edges',
   ]
);
