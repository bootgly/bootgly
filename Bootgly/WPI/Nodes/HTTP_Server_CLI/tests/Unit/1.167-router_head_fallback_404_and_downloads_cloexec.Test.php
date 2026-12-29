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
use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middleware;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame as H2Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Matcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RequestId;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\SecureHeaders;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test as HTTPTest;


return new Test(
   description: 'Router HEAD-to-GET fallback (RFC 9110 §9.3.2), mediated/touched 404 detection (HTTP/1.1 & HTTP/2), and Downloads O_CLOEXEC across pcntl_exec',
   test: new Assertions(Case: function (): Generator {
      // ! Save static and global state mutated during the test
      $WPI = WPI;
      $OldWPIServer = isSet($WPI->Server) ? $WPI->Server : null;
      $OldWPIRequest = isSet($WPI->Request) ? $WPI->Request : null;
      $OldWPIResponse = isSet($WPI->Response) ? $WPI->Response : null;
      $OldWPIRouter = isSet($WPI->Router) ? $WPI->Router : null;
      $savedDisplay = Display::$segments;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $savedDecoders = TCP_Server_CLI::$Decoders;
      $savedListenerProtocols = TCP_Server_CLI::$ListenerProtocols;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $oldHealth = HTTP_Server_CLI::$health;
      $oldHealths = HTTP_Server_CLI::$healths;
      $oldMetrics = HTTP_Server_CLI::$metrics;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $oldTests = isSet(SAPI::$Tests) ? SAPI::$Tests : null;
      $OldEnvironment = SAPI::$Environment;
      $OldCatcher = Catcher::$Environment;
      $OldEmitter = Emitter::$Instance;
      $oldAllowedHosts = Request::$allowedHosts;
      $oldMaxBodySize = Request::$maxBodySize;
      $oldMaxFileSize = Request::$maxFileSize;
      $oldMaxStreamBodySize = Request::$maxStreamBodySize;
      $OldStreamed = Decoder_HTTP2::$Streamed;

      $SaveDownloads = Closure::bind(static fn (): array => [
         'counter' => Downloads::$counter,
         'counterfile' => Downloads::$counterfile,
         'device' => Downloads::$device,
         'inode' => Downloads::$inode,
         'PID' => Downloads::$PID,
         'tracked' => Downloads::$tracked,
      ], null, Downloads::class);
      $RestoreDownloads = Closure::bind(static function (array $state): void {
         $current = Downloads::$counter;
         if (is_resource($current) && $current !== $state['counter']) {
            @fclose($current);
         }
         Downloads::$counter = $state['counter'];
         Downloads::$counterfile = $state['counterfile'];
         Downloads::$device = $state['device'];
         Downloads::$inode = $state['inode'];
         Downloads::$PID = $state['PID'];
         Downloads::$tracked = $state['tracked'];
      }, null, Downloads::class);
      $savedDownloads = $SaveDownloads();

      $Sockets = [];
      $Live = [];
      $tempRoot = null;

      try {
         Display::show(Display::NONE);
         Timer::del();
         Cache::flush();

         $tempRoot = Temporaries::reserve('cluster-a-http');

         TCP_Server_CLI::$context = [];
         $Server = new HTTP_Server_CLI(Modes::Test);
         $Server->configure(new Configs(host: '127.0.0.1', port: 18267, workers: 1));
         $Collection = new Connections($Server);
         $TestEvent = new Select($Collection);
         TCP_Server_CLI::$Event = $TestEvent;
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Decoders = [];
         TCP_Server_CLI::$Encoder = new Encoder_;
         $WPI->Server = $Server;
         HTTP_Server_CLI::$Router = new Router;
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Response = new Response;
         HTTP_Server_CLI::$health = null;
         HTTP_Server_CLI::$healths = [];
         HTTP_Server_CLI::$metrics = null;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Environment = Environments::Test;
         Catcher::$Environment = null;
         Request::$allowedHosts = [];
         Emitter::$Instance = new Emitter;
         Decoder_HTTP2::$Streamed = null;

         $MakeConn = static function () use (&$Sockets, &$Live): array {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('stream_socket_pair failed');
            }
            stream_set_blocking($Pair[0], false);
            stream_set_blocking($Pair[1], false);
            $Sockets[] = $Pair[0];
            $Sockets[] = $Pair[1];
            $Conn = new Connection($Pair[0], '127.0.0.1', 56000 + count($Live));
            $Live[] = $Conn;

            return [$Conn, $Pair[0], $Pair[1]];
         };

         /**
          * Dispatch one HTTP/1.1 wire request on a persistent worker Response.
          *
          * @return array{code:int,cl:null|int,body:string,raw:string}
          */
         $RunH1 = static function (string $method, string $URI, array $headers = []) use ($MakeConn): array {
            [$Conn] = $MakeConn();
            $lines = "{$method} {$URI} HTTP/1.1\r\nHost: localhost\r\n";
            foreach ($headers as $k => $v) {
               $lines .= "{$k}: {$v}\r\n";
            }
            $lines .= "\r\n";
            HTTP_Server_CLI::$Request = new Request;
            HTTP_Server_CLI::$Decoder = new Decoder_;
            $State = HTTP_Server_CLI::$Request->decode($Conn, $lines, strlen($lines));
            if ($State !== States::Complete) {
               throw new RuntimeException("HTTP/1.1 Request::decode failed for {$method} {$URI}");
            }
            $len = null;
            $raw = Encoder_::encode($Conn, $len);
            $sep = strpos($raw, "\r\n\r\n");
            $head = $sep !== false ? substr($raw, 0, $sep) : $raw;
            $body = $sep !== false ? substr($raw, $sep + 4) : '';
            $code = preg_match('/\AHTTP\/1\.1 ([0-9]{3})\b/', $head, $m) === 1 ? (int) $m[1] : 0;
            $cl = preg_match('/^Content-Length:\s*([0-9]+)$/im', $head, $cm) === 1 ? (int) $cm[1] : null;

            return [
               'code' => $code,
               'cl' => $cl,
               'body' => $body,
               'raw' => $raw,
            ];
         };

         /**
          * Dispatch a batch of HTTP/2 streams on one connection and parse response frames per stream.
          *
          * @param array<int,array{0:string,1:string,2?:array<int,array{0:string,1:string}>,3?:bool,4?:null|string}> $requests
          *
          * @return array<int,array{code:int,statuses:array<int,int>,headers:array<string,string>,data:string,dataFrames:int,endStreamOnHeaders:bool}>
          */
         $RunH2 = static function (array $requests) use ($MakeConn): array {
            [$Conn, $Sock, $Peer] = $MakeConn();
            $H2 = new Decoder_HTTP2;
            $Conn->Decoder = $H2;
            $Conn->decoded = $H2;
            $wire = HTTP2::PREFACE . H2Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '');
            $sid = 1;
            $streamOrder = [];
            foreach ($requests as $index => $req) {
               $extra = $req[2] ?? [];
               $endStream = $req[3] ?? true;
               $data = $req[4] ?? null;
               $list = [
                  [':method', $req[0]],
                  [':scheme', 'http'],
                  [':path', $req[1]],
                  [':authority', 'localhost'],
                  ...$extra,
               ];
               $flags = HTTP2::FLAG_END_HEADERS | ($endStream && $data === null ? HTTP2::FLAG_END_STREAM : 0);
               $wire .= H2Frame::pack(
                  HTTP2::FRAME_HEADERS,
                  $flags,
                  $sid,
                  HPACK::encode($list)
               );
               if ($data !== null) {
                  $wire .= H2Frame::pack(
                     HTTP2::FRAME_DATA,
                     $endStream ? HTTP2::FLAG_END_STREAM : 0,
                     $sid,
                     $data
                  );
               }
               $streamOrder[$sid] = $index;
               $sid += 2;
            }
            $totalLen = strlen($wire);
            $off = 0;
            while ($off < $totalLen) {
               $n = @fwrite($Peer, substr($wire, $off));
               if ($n === false || $n === 0) {
                  $Conn->reading($Sock);
                  continue;
               }
               $off += $n;
            }
            $Conn->reading($Sock);
            while (is_resource($Sock)) {
               $r = [$Sock];
               $w = $e = null;
               if (@stream_select($r, $w, $e, 0, 0) !== 1) {
                  break;
               }
               $Conn->reading($Sock);
            }
            $out = '';
            while (($chunk = @fread($Peer, 65536)) !== false && $chunk !== '') {
               $out .= $chunk;
            }
            $H2->disconnect();

            $HPACK = new HPACK(4096);
            $parsed = [];
            $pos = 0;
            $total = strlen($out);
            while ($pos + 9 <= $total) {
               $len = (ord($out[$pos]) << 16) | (ord($out[$pos + 1]) << 8) | ord($out[$pos + 2]);
               $type = ord($out[$pos + 3]);
               $flags = ord($out[$pos + 4]);
               $stream = ((ord($out[$pos + 5]) & 0x7F) << 24)
                  | (ord($out[$pos + 6]) << 16)
                  | (ord($out[$pos + 7]) << 8)
                  | ord($out[$pos + 8]);
               $payload = substr($out, $pos + 9, $len);
               $pos += 9 + $len;

               if (isSet($streamOrder[$stream]) === false) {
                  continue;
               }
               $idx = $streamOrder[$stream];
               $parsed[$idx] ??= [
                  'code' => 0,
                  'statuses' => [],
                  'headers' => [],
                  'data' => '',
                  'dataFrames' => 0,
                  'endStreamOnHeaders' => false,
               ];

               if ($type === HTTP2::FRAME_HEADERS) {
                  $decoded = $HPACK->decode($payload, PHP_INT_MAX) ?? [];
                  foreach ($decoded as [$name, $value]) {
                     if ($name === ':status') {
                        $parsed[$idx]['statuses'][] = (int) $value;
                     }
                     $parsed[$idx]['headers'][$name] = $value;
                  }
                  $parsed[$idx]['code'] = (int) ($parsed[$idx]['headers'][':status'] ?? 0);
                  $parsed[$idx]['endStreamOnHeaders'] = ($flags & HTTP2::FLAG_END_STREAM) !== 0;
               }
               else if ($type === HTTP2::FRAME_DATA) {
                  $parsed[$idx]['data'] .= $payload;
                  $parsed[$idx]['dataFrames']++;
               }
            }

            return $parsed;
         };

         $TagMw = static fn (string $name, string $val): Middleware => new class($name, $val) implements Middleware {
            private string $name;
            private string $val;
            public function __construct (string $name, string $val)
            {
               $this->name = $name;
               $this->val = $val;
            }
            public function process (object $Request, object $Response, Closure $Next): object
            {
               /** @var Response $Out */
               $Out = $Next($Request, $Response);
               $Out->Header->set($this->name, $this->val);

               return $Out;
            }
         };

         // =================================================================
         // # 1. Item 40 — HEAD fallback to GET (static, root, serve, dynamic,
         //      precedence, cache safety, HTTP/1.1 & HTTP/2)
         // =================================================================
         $GroupMw = $TagMw('X-Group', 'api');
         $RouteMw = $TagMw('X-Route', 'leaf');
         HTTP_Server_CLI::$Router = new Router;
         HTTP_Server_CLI::$Response = new Response;
         SAPI::$Middlewares = new Middlewares;
         Cache::flush();
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Rt) use ($GroupMw, $RouteMw): Generator {
            $Rt->intercept(new SecureHeaders);
            yield $Rt->route('/', static fn (Request $R, Response $P): Response => $P->send("root!\n"), 'GET');
            yield $Rt->route('/a', static fn (Request $R, Response $P): Response => $P->send("a\n"), 'GET', middlewares: [$RouteMw]);
            yield $Rt->serve('/fixed', 'fixed-body', 'GET');
            yield $Rt->route('/created', static fn (Request $R, Response $P): Response => $P(code: 201, body: 'created'), 'GET');
            yield $Rt->route('/cached', static fn (Request $R, Response $P): Response => $P->send('cached-wire'), 'GET', cache: ['TTL' => 60]);
            // Explicit HEAD after GET
            yield $Rt->route('/exp-after', static fn (Request $R, Response $P): Response => $P->send('from-get'), 'GET');
            yield $Rt->route('/exp-after', static function (Request $R, Response $P): Response {
               $P->Header->set('X-Which', 'head-after');
               return $P->send('from-head-after');
            }, 'HEAD');
            // Explicit HEAD before GET
            yield $Rt->route('/exp-before', static function (Request $R, Response $P): Response {
               $P->Header->set('X-Which', 'head-before');
               return $P->send('from-head-before');
            }, 'HEAD');
            yield $Rt->route('/exp-before', static fn (Request $R, Response $P): Response => $P->send('from-get'), 'GET');
            // Method-less vs GET on same static path (RFC 9110 §9.3.2: GET wins over method-less on HEAD)
            yield $Rt->route('/any-static', static function (Request $R, Response $P): Response {
               $P->Header->set('X-Which', 'get-static');
               return $P->send('from-get');
            }, 'GET');
            yield $Rt->route('/any-static', static function (Request $R, Response $P): Response {
               $P->Header->set('X-Which', 'any');
               return $P->send('from-any');
            });
            // [GET, HEAD] explicit pair
            yield $Rt->route('/pair', static fn (Request $R, Response $P): Response => $P->send('pair-ok'), ['GET', 'HEAD']);
            // Non-GET static routes
            yield $Rt->route('/post-only', static fn (Request $R, Response $P): Response => $P->send('posted'), 'POST');
            yield $Rt->route('/put-only', static fn (Request $R, Response $P): Response => $P->send('putted'), 'PUT');
            yield $Rt->route('/del-only', static fn (Request $R, Response $P): Response => $P->send('deleted'), 'DELETE');
            // Dynamic routes: simple, constrained, catch-all prefix, duplicate params
            yield $Rt->route('/users/:id', static fn (Request $R, Response $P): Response => $P->send("user:{$Rt->Route->Params->id}"), 'GET');
            yield $Rt->route('/orders/:oid<int>', static fn (Request $R, Response $P): Response => $P->send("order:{$Rt->Route->Params->oid}"), 'GET');
            yield $Rt->route('/files/:path*', static fn (Request $R, Response $P): Response => $P->send("file:{$Rt->Route->Params->path}"), 'GET');
            yield $Rt->route('/dup/:id/x/:id', static fn (Request $R, Response $P): Response => $P->send(implode(',', (array) $Rt->Route->Params->id)), 'GET');
            // Dynamic explicit HEAD AFTER GET (must still win!)
            yield $Rt->route('/dyn-exp/:id', static fn (Request $R, Response $P): Response => $P->send("get:{$Rt->Route->Params->id}"), 'GET');
            yield $Rt->route('/dyn-exp/:id', static function (Request $R, Response $P) use ($Rt): Response {
               $P->Header->set('X-Which', 'dyn-head');
               return $P->send("head:{$Rt->Route->Params->id}");
            }, 'HEAD');
            // Dynamic method-less AFTER GET (RFC 9110 §9.3.2: earlier GET wins over later method-less on HEAD)
            yield $Rt->route('/dyn-any/:id', static function (Request $R, Response $P) use ($Rt): Response {
               $P->Header->set('X-Which', 'dyn-get');
               return $P->send("get:{$Rt->Route->Params->id}");
            }, 'GET');
            yield $Rt->route('/dyn-any/:id', static function (Request $R, Response $P) use ($Rt): Response {
               $P->Header->set('X-Which', 'dyn-any');
               return $P->send("any:{$Rt->Route->Params->id}");
            });
            // Non-GET dynamic route
            yield $Rt->route('/dyn-post/:id', static fn (Request $R, Response $P): Response => $P->send('posted'), 'POST');
            // Overlapping dynamic GET routes (M05: first registered GET must win over later GET)
            yield $Rt->route('/overlap/:first', static function (Request $R, Response $P) use ($Rt): Response {
               $P->Header->set('X-Overlap', 'first');
               return $P->send("one:{$Rt->Route->Params->first}");
            }, 'GET');
            yield $Rt->route('/overlap/:second', static function (Request $R, Response $P) use ($Rt): Response {
               $P->Header->set('X-Overlap', 'second');
               return $P->send("two:{$Rt->Route->Params->second}");
            }, 'GET');
            // Param-first sibling bucket (M06b: $headFallback from literal bucket must survive param-first bucket scan)
            yield $Rt->route('/:org/only-post', static fn (Request $R, Response $P): Response => $P->send('org-post'), 'POST');
            // Nested GET group with group middleware
            yield $Rt->route('/api/:*', static function () use ($Rt, $GroupMw): Generator {
               $Rt->intercept($GroupMw);
               yield $Rt->route('items', static fn (Request $R, Response $P): Response => $P->send('items-list'));
               yield $Rt->route('items/:id<int>', static fn (Request $R, Response $P): Response => $P->send("item:{$Rt->Route->Params->id}"));
            }, 'GET');
         };

         $h1Root = $RunH1('HEAD', '/');
         $h1RootQ = $RunH1('HEAD', '/?q=1');
         $h1RootSlash = $RunH1('HEAD', '//');
         $h1Static = $RunH1('HEAD', '/a');
         $h1Serve = $RunH1('HEAD', '/fixed');
         $h1Created = $RunH1('HEAD', '/created');
         $h1CachedGet = $RunH1('GET', '/cached');
         $h1CachedHead = $RunH1('HEAD', '/cached');
         $h1CachedGet2 = $RunH1('GET', '/cached');
         $h1ExpAfter = $RunH1('HEAD', '/exp-after');
         $h1ExpBefore = $RunH1('HEAD', '/exp-before');
         $h1AnyStatic = $RunH1('HEAD', '/any-static');
         $h1AnyStaticPost = $RunH1('POST', '/any-static');
         $h1Pair = $RunH1('HEAD', '/pair');
         $h1PostOnly = $RunH1('HEAD', '/post-only');
         $h1PutOnly = $RunH1('HEAD', '/put-only');
         $h1DelOnly = $RunH1('HEAD', '/del-only');
         $h1Missing = $RunH1('HEAD', '/missing');
         $h1DynSimple = $RunH1('HEAD', '/users/42');
         $h1DynIntOk = $RunH1('HEAD', '/orders/99');
         $h1DynIntBad = $RunH1('HEAD', '/orders/abc');
         $h1DynPrefix = $RunH1('HEAD', '/files/a/b.txt');
         $h1DynDup = $RunH1('HEAD', '/dup/1/x/2');
         $h1DynExp = $RunH1('HEAD', '/dyn-exp/7');
         $h1DynAny = $RunH1('HEAD', '/dyn-any/7');
         $h1DynAnyPost = $RunH1('POST', '/dyn-any/7');
         $h1DynPost = $RunH1('HEAD', '/dyn-post/7');
         $h1DynOverlap = $RunH1('HEAD', '/overlap/val');
         $h1GrpStatic = $RunH1('HEAD', '/api/items');
         $h1GrpDyn = $RunH1('HEAD', '/api/items/5');

         yield new Assertion(
            description: 'HTTP/1.1 HEAD falls back to GET on root, static, serve, dynamic, and group routes with exact Content-Length, empty body, middlewares, explicit HEAD > GET > method-less precedence, cache isolation, and 404 on non-GET/missing',
         )
            ->expect([
               'root' => $h1Root['code'] === 200 && $h1Root['cl'] === 6 && $h1Root['body'] === '' && str_contains($h1Root['raw'], 'X-Frame-Options: SAMEORIGIN'),
               'root_q' => $h1RootQ['code'] === 200 && $h1RootQ['cl'] === 6 && $h1RootQ['body'] === '',
               'root_slash' => $h1RootSlash['code'] === 200 && $h1RootSlash['cl'] === 6 && $h1RootSlash['body'] === '',
               'static' => $h1Static['code'] === 200 && $h1Static['cl'] === 2 && $h1Static['body'] === '' && str_contains($h1Static['raw'], 'X-Route: leaf') && str_contains($h1Static['raw'], 'X-Frame-Options: SAMEORIGIN'),
               'serve' => $h1Serve['code'] === 200 && $h1Serve['cl'] === 10 && $h1Serve['body'] === '',
               'created_201' => $h1Created['code'] === 201 && $h1Created['cl'] === 7 && $h1Created['body'] === '',
               'cached_safe' => $h1CachedGet['body'] === 'cached-wire' && $h1CachedHead['code'] === 200 && $h1CachedHead['cl'] === 11 && $h1CachedHead['body'] === '' && $h1CachedGet2['body'] === 'cached-wire',
               'exp_after' => $h1ExpAfter['code'] === 200 && $h1ExpAfter['cl'] === 15 && $h1ExpAfter['body'] === '' && str_contains($h1ExpAfter['raw'], 'X-Which: head-after'),
               'exp_before' => $h1ExpBefore['code'] === 200 && $h1ExpBefore['cl'] === 16 && $h1ExpBefore['body'] === '' && str_contains($h1ExpBefore['raw'], 'X-Which: head-before'),
               'any_static' => $h1AnyStatic['code'] === 200 && $h1AnyStatic['cl'] === 8 && $h1AnyStatic['body'] === '' && str_contains($h1AnyStatic['raw'], 'X-Which: get-static') && str_contains($h1AnyStaticPost['raw'], 'X-Which: any'),
               'pair' => $h1Pair['code'] === 200 && $h1Pair['cl'] === 7 && $h1Pair['body'] === '',
               'post_404' => $h1PostOnly['code'] === 404 && $h1PostOnly['body'] === '' && str_contains($h1PostOnly['raw'], 'X-Frame-Options: SAMEORIGIN'),
               'put_404' => $h1PutOnly['code'] === 404 && $h1PutOnly['body'] === '',
               'del_404' => $h1DelOnly['code'] === 404 && $h1DelOnly['body'] === '',
               'missing_404' => $h1Missing['code'] === 404 && $h1Missing['body'] === '',
               'dyn_simple' => $h1DynSimple['code'] === 200 && $h1DynSimple['cl'] === 7 && $h1DynSimple['body'] === '',
               'dyn_int_ok' => $h1DynIntOk['code'] === 200 && $h1DynIntOk['cl'] === 8 && $h1DynIntOk['body'] === '',
               'dyn_int_bad' => $h1DynIntBad['code'] === 404 && $h1DynIntBad['body'] === '',
               'dyn_prefix' => $h1DynPrefix['code'] === 200 && $h1DynPrefix['cl'] === 12 && $h1DynPrefix['body'] === '',
               'dyn_dup' => $h1DynDup['code'] === 200 && $h1DynDup['cl'] === 3 && $h1DynDup['body'] === '',
               'dyn_exp' => $h1DynExp['code'] === 200 && $h1DynExp['cl'] === 6 && $h1DynExp['body'] === '' && str_contains($h1DynExp['raw'], 'X-Which: dyn-head'),
               'dyn_any' => $h1DynAny['code'] === 200 && $h1DynAny['cl'] === 5 && $h1DynAny['body'] === '' && str_contains($h1DynAny['raw'], 'X-Which: dyn-get') && str_contains($h1DynAnyPost['raw'], 'X-Which: dyn-any'),
               'dyn_post_404' => $h1DynPost['code'] === 404 && $h1DynPost['body'] === '',
               'dyn_overlap_first' => $h1DynOverlap['code'] === 200 && $h1DynOverlap['cl'] === 7 && $h1DynOverlap['body'] === '' && str_contains($h1DynOverlap['raw'], 'X-Overlap: first'),
               'grp_static' => $h1GrpStatic['code'] === 200 && $h1GrpStatic['cl'] === 10 && $h1GrpStatic['body'] === '' && str_contains($h1GrpStatic['raw'], 'X-Group: api'),
               'grp_dyn' => $h1GrpDyn['code'] === 200 && $h1GrpDyn['cl'] === 6 && $h1GrpDyn['body'] === '' && str_contains($h1GrpDyn['raw'], 'X-Group: api'),
            ])
            ->to->be([
               'root' => true,
               'root_q' => true,
               'root_slash' => true,
               'static' => true,
               'serve' => true,
               'created_201' => true,
               'cached_safe' => true,
               'exp_after' => true,
               'exp_before' => true,
               'any_static' => true,
               'pair' => true,
               'post_404' => true,
               'put_404' => true,
               'del_404' => true,
               'missing_404' => true,
               'dyn_simple' => true,
               'dyn_int_ok' => true,
               'dyn_int_bad' => true,
               'dyn_prefix' => true,
               'dyn_dup' => true,
               'dyn_exp' => true,
               'dyn_any' => true,
               'dyn_post_404' => true,
               'dyn_overlap_first' => true,
               'grp_static' => true,
               'grp_dyn' => true,
            ])
            ->assert();

         // HTTP/2 HEAD -> GET parity (END_STREAM on HEADERS, exact content-length, 0 DATA frames)
         $h2Head = $RunH2([
            ['HEAD', '/'],
            ['HEAD', '/a'],
            ['HEAD', '/fixed'],
            ['HEAD', '/users/42'],
            ['HEAD', '/exp-after'],
            ['HEAD', '/dyn-exp/7'],
            ['HEAD', '/post-only'],
            ['HEAD', '/missing'],
            ['HEAD', '/any-static'],
            ['HEAD', '/dyn-any/7'],
         ]);
         yield new Assertion(
            description: 'HTTP/2 HEAD falls back to GET across root, static, serve, and dynamic routes with END_STREAM on HEADERS, exact content-length, zero DATA frames, explicit HEAD > GET > method-less precedence, and 404 on non-GET/missing',
         )
            ->expect([
               'root' => ($h2Head[0]['code'] ?? 0) === 200 && ($h2Head[0]['headers']['content-length'] ?? '') === '6' && ($h2Head[0]['dataFrames'] ?? -1) === 0 && ($h2Head[0]['endStreamOnHeaders'] ?? false),
               'static' => ($h2Head[1]['code'] ?? 0) === 200 && ($h2Head[1]['headers']['content-length'] ?? '') === '2' && ($h2Head[1]['dataFrames'] ?? -1) === 0 && ($h2Head[1]['endStreamOnHeaders'] ?? false) && ($h2Head[1]['headers']['x-route'] ?? '') === 'leaf',
               'serve' => ($h2Head[2]['code'] ?? 0) === 200 && ($h2Head[2]['headers']['content-length'] ?? '') === '10' && ($h2Head[2]['dataFrames'] ?? -1) === 0 && ($h2Head[2]['endStreamOnHeaders'] ?? false),
               'dyn' => ($h2Head[3]['code'] ?? 0) === 200 && ($h2Head[3]['headers']['content-length'] ?? '') === '7' && ($h2Head[3]['dataFrames'] ?? -1) === 0 && ($h2Head[3]['endStreamOnHeaders'] ?? false),
               'exp' => ($h2Head[4]['code'] ?? 0) === 200 && ($h2Head[4]['headers']['x-which'] ?? '') === 'head-after' && ($h2Head[4]['dataFrames'] ?? -1) === 0 && ($h2Head[4]['endStreamOnHeaders'] ?? false),
               'dyn_exp' => ($h2Head[5]['code'] ?? 0) === 200 && ($h2Head[5]['headers']['x-which'] ?? '') === 'dyn-head' && ($h2Head[5]['dataFrames'] ?? -1) === 0 && ($h2Head[5]['endStreamOnHeaders'] ?? false),
               'post_404' => ($h2Head[6]['code'] ?? 0) === 404 && ($h2Head[6]['dataFrames'] ?? -1) === 0 && ($h2Head[6]['endStreamOnHeaders'] ?? false),
               'missing_404' => ($h2Head[7]['code'] ?? 0) === 404 && ($h2Head[7]['dataFrames'] ?? -1) === 0 && ($h2Head[7]['endStreamOnHeaders'] ?? false),
               'any_static' => ($h2Head[8]['code'] ?? 0) === 200 && ($h2Head[8]['headers']['x-which'] ?? '') === 'get-static' && ($h2Head[8]['dataFrames'] ?? -1) === 0 && ($h2Head[8]['endStreamOnHeaders'] ?? false),
               'dyn_any' => ($h2Head[9]['code'] ?? 0) === 200 && ($h2Head[9]['headers']['x-which'] ?? '') === 'dyn-get' && ($h2Head[9]['dataFrames'] ?? -1) === 0 && ($h2Head[9]['endStreamOnHeaders'] ?? false),
            ])
            ->to->be([
               'root' => true,
               'static' => true,
               'serve' => true,
               'dyn' => true,
               'exp' => true,
               'dyn_exp' => true,
               'post_404' => true,
               'missing_404' => true,
               'any_static' => true,
               'dyn_any' => true,
            ])
            ->assert();

         // Item 40 (beta.4) exact RFC 9110 §9.3.2 precedence cases over HTTP/1.1 & HTTP/2:
         // GET /api/usuario/:id before method-less /api/:resto*, GET /a + method-less /a (405),
         // root GET + method-less, serve() GET + method-less, flattened group,
         // method-less-before-GET dynamic (100% GET parity), and method-less-before-HEAD dynamic.
         HTTP_Server_CLI::$Router = new Router;
         HTTP_Server_CLI::$Response = new Response;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Rt): Generator {
            yield $Rt->route('/', static function (Request $R, Response $P): Response {
               $P->Header->set('X-Root', 'get');
               return $P->send("root-get\n");
            }, 'GET');
            yield $Rt->route('/', static function (Request $R, Response $P): Response {
               $P->Header->set('X-Root', 'any');
               return $P(code: 405, body: "root-405\n");
            });
            yield $Rt->serve('/served', 'fixed-get', 'GET');
            yield $Rt->route('/served', static fn (Request $R, Response $P): Response => $P(code: 405, body: 'served-405'));
            yield $Rt->route('/api/usuario/:id', static fn (Request $R, Response $P): Response => $P->send("usuário\n"), 'GET');
            yield $Rt->route('/api/:resto*', static fn (Request $R, Response $P): Response => $P(code: 404, body: "a API não tem essa rota\n"));
            yield $Rt->route('/a', static fn (Request $R, Response $P): Response => $P->send("a\n"), 'GET');
            yield $Rt->route('/a', static fn (Request $R, Response $P): Response => $P(code: 405, body: "método não aceito\n"));
            // Method-less dynamic registered BEFORE GET: GET hits method-less, so HEAD must also hit method-less
            yield $Rt->route('/before/:id', static function (Request $R, Response $P) use ($Rt): Response {
               $P->Header->set('X-Order', 'any-first');
               return $P(code: 202, body: "any-before:{$Rt->Route->Params->id}");
            });
            yield $Rt->route('/before/:id', static function (Request $R, Response $P) use ($Rt): Response {
               $P->Header->set('X-Order', 'get-second');
               return $P->send("get-before:{$Rt->Route->Params->id}");
            }, 'GET');
            // Method-less dynamic registered BEFORE explicit HEAD: explicit HEAD must still win!
            yield $Rt->route('/head-after-any/:id', static function (Request $R, Response $P): Response {
               $P->Header->set('X-Order', 'any-first');
               return $P(code: 405, body: 'any-405');
            });
            yield $Rt->route('/head-after-any/:id', static function (Request $R, Response $P) use ($Rt): Response {
               $P->Header->set('X-Order', 'explicit-head');
               return $P->send("head:{$Rt->Route->Params->id}");
            }, 'HEAD');
            // Method-less exact bucket ahead of explicit HEAD catch-all bucket: explicit HEAD must still win!
            yield $Rt->route('/cross/:id', static fn (Request $R, Response $P): Response => $P(code: 405, body: 'cross-405'));
            yield $Rt->route('/cross/:path*', static function (Request $R, Response $P) use ($Rt): Response {
               $P->Header->set('X-Order', 'wild-head');
               return $P->send("wild:{$Rt->Route->Params->path}");
            }, 'HEAD');
            // Flattened method-less group: GET child ahead of method-less catch-all child
            yield $Rt->route('/grp/:*', static function () use ($Rt): Generator {
               yield $Rt->route('usuario/:id', static fn (Request $R, Response $P): Response => $P->send("grp:{$Rt->Route->Params->id}"), 'GET');
               yield $Rt->route(':resto*', static fn (Request $R, Response $P): Response => $P(code: 404, body: 'grp-404'));
            });
         };

         $i40H1 = [
            'get_usuario' => $RunH1('GET', '/api/usuario/7'),
            'head_usuario' => $RunH1('HEAD', '/api/usuario/7'),
            'get_nada' => $RunH1('GET', '/api/nada'),
            'head_nada' => $RunH1('HEAD', '/api/nada'),
            'get_a' => $RunH1('GET', '/a'),
            'head_a' => $RunH1('HEAD', '/a'),
            'post_a' => $RunH1('POST', '/a'),
            'get_root' => $RunH1('GET', '/'),
            'head_root' => $RunH1('HEAD', '/'),
            'post_root' => $RunH1('POST', '/'),
            'head_served' => $RunH1('HEAD', '/served'),
            'post_served' => $RunH1('POST', '/served'),
            'get_before' => $RunH1('GET', '/before/7'),
            'head_before' => $RunH1('HEAD', '/before/7'),
            'get_head_after_any' => $RunH1('GET', '/head-after-any/7'),
            'head_head_after_any' => $RunH1('HEAD', '/head-after-any/7'),
            'get_cross' => $RunH1('GET', '/cross/7'),
            'head_cross' => $RunH1('HEAD', '/cross/7'),
            'get_grp_ok' => $RunH1('GET', '/grp/usuario/7'),
            'head_grp_ok' => $RunH1('HEAD', '/grp/usuario/7'),
            'head_grp_404' => $RunH1('HEAD', '/grp/nada'),
         ];

         $i40H2 = $RunH2([
            ['GET', '/api/usuario/7'],
            ['HEAD', '/api/usuario/7'],
            ['GET', '/api/nada'],
            ['HEAD', '/api/nada'],
            ['GET', '/a'],
            ['HEAD', '/a'],
            ['POST', '/a'],
            ['GET', '/'],
            ['HEAD', '/'],
            ['POST', '/'],
            ['HEAD', '/served'],
            ['POST', '/served'],
            ['GET', '/before/7'],
            ['HEAD', '/before/7'],
            ['GET', '/head-after-any/7'],
            ['HEAD', '/head-after-any/7'],
            ['GET', '/cross/7'],
            ['HEAD', '/cross/7'],
            ['GET', '/grp/usuario/7'],
            ['HEAD', '/grp/usuario/7'],
            ['HEAD', '/grp/nada'],
         ]);

         yield new Assertion(
            description: 'Item 40 (RFC 9110 §9.3.2): explicit HEAD first, else exact GET parity across /api/usuario/7, /api/nada, /a, root, serve(), flattened group, method-less-before-GET, and method-less-before-HEAD over HTTP/1.1 & HTTP/2',
         )
            ->expect([
               'h1_usuario' => $i40H1['get_usuario']['code'] === 200 && $i40H1['head_usuario']['code'] === 200 && $i40H1['head_usuario']['cl'] === strlen("usuário\n") && $i40H1['head_usuario']['body'] === '',
               'h1_nada' => $i40H1['get_nada']['code'] === 404 && $i40H1['head_nada']['code'] === 404 && $i40H1['head_nada']['cl'] === strlen("a API não tem essa rota\n") && $i40H1['head_nada']['body'] === '',
               'h1_a' => $i40H1['get_a']['code'] === 200 && $i40H1['head_a']['code'] === 200 && $i40H1['head_a']['cl'] === 2 && $i40H1['head_a']['body'] === '' && $i40H1['post_a']['code'] === 405,
               'h1_root' => $i40H1['get_root']['code'] === 200 && $i40H1['head_root']['code'] === 200 && str_contains($i40H1['head_root']['raw'], 'X-Root: get') && $i40H1['post_root']['code'] === 405 && str_contains($i40H1['post_root']['raw'], 'X-Root: any'),
               'h1_served' => $i40H1['head_served']['code'] === 200 && $i40H1['head_served']['cl'] === 9 && $i40H1['head_served']['body'] === '' && $i40H1['post_served']['code'] === 405,
               'h1_before' => $i40H1['get_before']['code'] === 202 && $i40H1['head_before']['code'] === 202 && str_contains($i40H1['head_before']['raw'], 'X-Order: any-first') && $i40H1['head_before']['cl'] === 12 && $i40H1['head_before']['body'] === '',
               'h1_head_after_any' => $i40H1['get_head_after_any']['code'] === 405 && $i40H1['head_head_after_any']['code'] === 200 && str_contains($i40H1['head_head_after_any']['raw'], 'X-Order: explicit-head') && $i40H1['head_head_after_any']['cl'] === 6 && $i40H1['head_head_after_any']['body'] === '',
               'h1_cross' => $i40H1['get_cross']['code'] === 405 && $i40H1['head_cross']['code'] === 200 && str_contains($i40H1['head_cross']['raw'], 'X-Order: wild-head') && $i40H1['head_cross']['cl'] === 6 && $i40H1['head_cross']['body'] === '',
               'h1_grp' => $i40H1['get_grp_ok']['code'] === 200 && $i40H1['head_grp_ok']['code'] === 200 && $i40H1['head_grp_ok']['cl'] === 5 && $i40H1['head_grp_ok']['body'] === '' && $i40H1['head_grp_404']['code'] === 404 && $i40H1['head_grp_404']['body'] === '',
               'h2_usuario' => ($i40H2[0]['code'] ?? 0) === 200 && ($i40H2[1]['code'] ?? 0) === 200 && ($i40H2[1]['headers']['content-length'] ?? '') === (string) strlen("usuário\n") && ($i40H2[1]['dataFrames'] ?? -1) === 0 && ($i40H2[1]['endStreamOnHeaders'] ?? false),
               'h2_nada' => ($i40H2[2]['code'] ?? 0) === 404 && ($i40H2[3]['code'] ?? 0) === 404 && ($i40H2[3]['headers']['content-length'] ?? '') === (string) strlen("a API não tem essa rota\n") && ($i40H2[3]['dataFrames'] ?? -1) === 0 && ($i40H2[3]['endStreamOnHeaders'] ?? false),
               'h2_a' => ($i40H2[4]['code'] ?? 0) === 200 && ($i40H2[5]['code'] ?? 0) === 200 && ($i40H2[5]['headers']['content-length'] ?? '') === '2' && ($i40H2[5]['dataFrames'] ?? -1) === 0 && ($i40H2[5]['endStreamOnHeaders'] ?? false) && ($i40H2[6]['code'] ?? 0) === 405,
               'h2_root' => ($i40H2[7]['code'] ?? 0) === 200 && ($i40H2[8]['code'] ?? 0) === 200 && ($i40H2[8]['headers']['x-root'] ?? '') === 'get' && ($i40H2[8]['dataFrames'] ?? -1) === 0 && ($i40H2[9]['code'] ?? 0) === 405,
               'h2_served' => ($i40H2[10]['code'] ?? 0) === 200 && ($i40H2[10]['headers']['content-length'] ?? '') === '9' && ($i40H2[10]['dataFrames'] ?? -1) === 0 && ($i40H2[11]['code'] ?? 0) === 405,
               'h2_before' => ($i40H2[12]['code'] ?? 0) === 202 && ($i40H2[13]['code'] ?? 0) === 202 && ($i40H2[13]['headers']['x-order'] ?? '') === 'any-first' && ($i40H2[13]['dataFrames'] ?? -1) === 0 && ($i40H2[13]['endStreamOnHeaders'] ?? false),
               'h2_head_after_any' => ($i40H2[14]['code'] ?? 0) === 405 && ($i40H2[15]['code'] ?? 0) === 200 && ($i40H2[15]['headers']['x-order'] ?? '') === 'explicit-head' && ($i40H2[15]['dataFrames'] ?? -1) === 0 && ($i40H2[15]['endStreamOnHeaders'] ?? false),
               'h2_cross' => ($i40H2[16]['code'] ?? 0) === 405 && ($i40H2[17]['code'] ?? 0) === 200 && ($i40H2[17]['headers']['x-order'] ?? '') === 'wild-head' && ($i40H2[17]['dataFrames'] ?? -1) === 0 && ($i40H2[17]['endStreamOnHeaders'] ?? false),
               'h2_grp' => ($i40H2[18]['code'] ?? 0) === 200 && ($i40H2[19]['code'] ?? 0) === 200 && ($i40H2[19]['dataFrames'] ?? -1) === 0 && ($i40H2[20]['code'] ?? 0) === 404 && ($i40H2[20]['dataFrames'] ?? -1) === 0,
            ])
            ->to->be([
               'h1_usuario' => true,
               'h1_nada' => true,
               'h1_a' => true,
               'h1_root' => true,
               'h1_served' => true,
               'h1_before' => true,
               'h1_head_after_any' => true,
               'h1_cross' => true,
               'h1_grp' => true,
               'h2_usuario' => true,
               'h2_nada' => true,
               'h2_a' => true,
               'h2_root' => true,
               'h2_served' => true,
               'h2_before' => true,
               'h2_head_after_any' => true,
               'h2_cross' => true,
               'h2_grp' => true,
            ])
            ->assert();

         // R1-01 (RFC 9110 §9.3.2): ['GET', 'HEAD'] routes follow GET scan order when an
         // earlier GET or method-less route already matches (never stealing HEAD from a
         // narrower fallback or guard), while dedicated HEAD-only routes still override.
         HTTP_Server_CLI::$Router = new Router;
         HTTP_Server_CLI::$Response = new Response;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Rt): Generator {
            // Shape 1: Item 40 table + wide /:bucket/:key ['GET', 'HEAD']
            yield $Rt->route('/api/usuario/:id', static fn (Request $R, Response $P): Response => $P->send("usuário\n"), 'GET');
            yield $Rt->route('/api/:resto*', static fn (Request $R, Response $P): Response => $P(code: 404, body: "a API não tem essa rota\n"));
            // Shape 2: Method-less guard /private/:key (403) ahead of wide /:bucket/:key ['GET', 'HEAD']
            yield $Rt->route('/private/:key', static function (Request $R, Response $P): Response {
               $P->Header->set('X-Guard', 'private-403');
               return $P(code: 403, body: 'forbidden');
            });
            // Shape 3a: Exact method-less /files/:id ahead of /files/:path* ['GET', 'HEAD']
            yield $Rt->route('/files/:id', static function (Request $R, Response $P): Response {
               $P->Header->set('X-Guard', 'files-exact');
               return $P(code: 403, body: 'file-guard');
            });
            yield $Rt->route('/files/:path*', static fn (Request $R, Response $P): Response => $P->send('file-wide'), ['GET', 'HEAD']);
            // Shape 3b: Same-bucket method-less before ['GET', 'HEAD']
            yield $Rt->route('/same-any/:id', static function (Request $R, Response $P): Response {
               $P->Header->set('X-Same', 'any-first');
               return $P(code: 403, body: 'same-any');
            });
            yield $Rt->route('/same-any/:id', static fn (Request $R, Response $P): Response => $P->send('same-gh'), ['GET', 'HEAD']);
            // Shape 3c: Same-bucket GET before ['GET', 'HEAD']
            yield $Rt->route('/same-get/:id', static function (Request $R, Response $P): Response {
               $P->Header->set('X-Same', 'get-first');
               return $P(code: 202, body: 'same-get');
            }, 'GET');
            yield $Rt->route('/same-get/:id', static fn (Request $R, Response $P): Response => $P->send('same-gh'), ['GET', 'HEAD']);
            // Shape 3d: Method-less + ['GET', 'HEAD'] + dedicated ['HEAD'] (dedicated HEAD still wins!)
            yield $Rt->route('/ded-head/:id', static fn (Request $R, Response $P): Response => $P(code: 403, body: 'ded-any'));
            yield $Rt->route('/ded-head/:id', static fn (Request $R, Response $P): Response => $P->send('ded-gh'), ['GET', 'HEAD']);
            yield $Rt->route('/ded-head/:id', static function (Request $R, Response $P): Response {
               $P->Header->set('X-Same', 'dedicated-head');
               return $P(code: 204, body: '');
            }, 'HEAD');
            // Wide param-first ['GET', 'HEAD'] (must answer /public/file on both GET and HEAD, never /api/nada or /private/7)
            yield $Rt->route('/:bucket/:key', static fn (Request $R, Response $P): Response => $P->send('public-obj'), ['GET', 'HEAD']);
         };

         $r101H1 = [
            'get_usuario' => $RunH1('GET', '/api/usuario/7'),
            'head_usuario' => $RunH1('HEAD', '/api/usuario/7'),
            'get_nada' => $RunH1('GET', '/api/nada'),
            'head_nada' => $RunH1('HEAD', '/api/nada'),
            'get_public' => $RunH1('GET', '/public/file'),
            'head_public' => $RunH1('HEAD', '/public/file'),
            'get_private' => $RunH1('GET', '/private/7'),
            'head_private' => $RunH1('HEAD', '/private/7'),
            'get_files' => $RunH1('GET', '/files/7'),
            'head_files' => $RunH1('HEAD', '/files/7'),
            'get_same_any' => $RunH1('GET', '/same-any/7'),
            'head_same_any' => $RunH1('HEAD', '/same-any/7'),
            'get_same_get' => $RunH1('GET', '/same-get/7'),
            'head_same_get' => $RunH1('HEAD', '/same-get/7'),
            'get_ded_head' => $RunH1('GET', '/ded-head/7'),
            'head_ded_head' => $RunH1('HEAD', '/ded-head/7'),
         ];

         $r101H2 = $RunH2([
            ['GET', '/api/usuario/7'],
            ['HEAD', '/api/usuario/7'],
            ['GET', '/api/nada'],
            ['HEAD', '/api/nada'],
            ['GET', '/public/file'],
            ['HEAD', '/public/file'],
            ['GET', '/private/7'],
            ['HEAD', '/private/7'],
            ['GET', '/files/7'],
            ['HEAD', '/files/7'],
            ['GET', '/same-any/7'],
            ['HEAD', '/same-any/7'],
            ['GET', '/same-get/7'],
            ['HEAD', '/same-get/7'],
            ['GET', '/ded-head/7'],
            ['HEAD', '/ded-head/7'],
         ]);

         yield new Assertion(
            description: 'R1-01: [GET, HEAD] follows GET scan order after earlier GET/method-less routes across wide param-first, wildcard, and same-bucket shapes over HTTP/1.1 & HTTP/2, while dedicated HEAD-without-GET still overrides',
         )
            ->expect([
               'h1_usuario' => $r101H1['get_usuario']['code'] === 200 && $r101H1['head_usuario']['code'] === 200 && $r101H1['head_usuario']['body'] === '',
               'h1_nada_404' => $r101H1['get_nada']['code'] === 404 && $r101H1['head_nada']['code'] === 404 && $r101H1['head_nada']['body'] === '',
               'h1_public_200' => $r101H1['get_public']['code'] === 200 && $r101H1['head_public']['code'] === 200 && $r101H1['head_public']['cl'] === 10 && $r101H1['head_public']['body'] === '',
               'h1_private_403' => $r101H1['get_private']['code'] === 403 && $r101H1['head_private']['code'] === 403 && str_contains($r101H1['head_private']['raw'], 'X-Guard: private-403') && $r101H1['head_private']['body'] === '',
               'h1_files_403' => $r101H1['get_files']['code'] === 403 && $r101H1['head_files']['code'] === 403 && str_contains($r101H1['head_files']['raw'], 'X-Guard: files-exact') && $r101H1['head_files']['body'] === '',
               'h1_same_any_403' => $r101H1['get_same_any']['code'] === 403 && $r101H1['head_same_any']['code'] === 403 && str_contains($r101H1['head_same_any']['raw'], 'X-Same: any-first') && $r101H1['head_same_any']['body'] === '',
               'h1_same_get_202' => $r101H1['get_same_get']['code'] === 202 && $r101H1['head_same_get']['code'] === 202 && str_contains($r101H1['head_same_get']['raw'], 'X-Same: get-first') && $r101H1['head_same_get']['body'] === '',
               'h1_ded_head_204' => $r101H1['get_ded_head']['code'] === 403 && $r101H1['head_ded_head']['code'] === 204 && str_contains($r101H1['head_ded_head']['raw'], 'X-Same: dedicated-head') && $r101H1['head_ded_head']['body'] === '',
               'h2_usuario' => ($r101H2[0]['code'] ?? 0) === 200 && ($r101H2[1]['code'] ?? 0) === 200 && ($r101H2[1]['dataFrames'] ?? -1) === 0 && ($r101H2[1]['endStreamOnHeaders'] ?? false),
               'h2_nada_404' => ($r101H2[2]['code'] ?? 0) === 404 && ($r101H2[3]['code'] ?? 0) === 404 && ($r101H2[3]['dataFrames'] ?? -1) === 0 && ($r101H2[3]['endStreamOnHeaders'] ?? false),
               'h2_public_200' => ($r101H2[4]['code'] ?? 0) === 200 && ($r101H2[5]['code'] ?? 0) === 200 && ($r101H2[5]['headers']['content-length'] ?? '') === '10' && ($r101H2[5]['dataFrames'] ?? -1) === 0,
               'h2_private_403' => ($r101H2[6]['code'] ?? 0) === 403 && ($r101H2[7]['code'] ?? 0) === 403 && ($r101H2[7]['headers']['x-guard'] ?? '') === 'private-403' && ($r101H2[7]['dataFrames'] ?? -1) === 0,
               'h2_files_403' => ($r101H2[8]['code'] ?? 0) === 403 && ($r101H2[9]['code'] ?? 0) === 403 && ($r101H2[9]['headers']['x-guard'] ?? '') === 'files-exact' && ($r101H2[9]['dataFrames'] ?? -1) === 0,
               'h2_same_any_403' => ($r101H2[10]['code'] ?? 0) === 403 && ($r101H2[11]['code'] ?? 0) === 403 && ($r101H2[11]['headers']['x-same'] ?? '') === 'any-first' && ($r101H2[11]['dataFrames'] ?? -1) === 0,
               'h2_same_get_202' => ($r101H2[12]['code'] ?? 0) === 202 && ($r101H2[13]['code'] ?? 0) === 202 && ($r101H2[13]['headers']['x-same'] ?? '') === 'get-first' && ($r101H2[13]['dataFrames'] ?? -1) === 0,
               'h2_ded_head_204' => ($r101H2[14]['code'] ?? 0) === 403 && ($r101H2[15]['code'] ?? 0) === 204 && ($r101H2[15]['headers']['x-same'] ?? '') === 'dedicated-head' && ($r101H2[15]['dataFrames'] ?? -1) === 0,
            ])
            ->to->be([
               'h1_usuario' => true,
               'h1_nada_404' => true,
               'h1_public_200' => true,
               'h1_private_403' => true,
               'h1_files_403' => true,
               'h1_same_any_403' => true,
               'h1_same_get_202' => true,
               'h1_ded_head_204' => true,
               'h2_usuario' => true,
               'h2_nada_404' => true,
               'h2_public_200' => true,
               'h2_private_403' => true,
               'h2_files_403' => true,
               'h2_same_any_403' => true,
               'h2_same_get_202' => true,
               'h2_ded_head_204' => true,
            ])
            ->assert();

         // GET route alongside /* catch-all: HEAD hits GET route, never catch-all; non-GET hits catch-all
         HTTP_Server_CLI::$Router = new Router;
         HTTP_Server_CLI::$Response = new Response;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Rt): Generator {
            yield $Rt->route('/a', static fn (Request $R, Response $P): Response => $P->send('static-a'), 'GET');
            yield $Rt->route('/u/:id', static fn (Request $R, Response $P): Response => $P->send("dyn-{$Rt->Route->Params->id}"), 'GET');
            yield $Rt->route('/only-post', static fn (Request $R, Response $P): Response => $P->send('p'), 'POST');
            yield $Rt->route('/*', static fn (Request $R, Response $P): Response => $P(code: 404, body: 'catch-all'));
         };
         $cStatic = $RunH1('HEAD', '/a');
         $cDyn = $RunH1('HEAD', '/u/9');
         $cPost = $RunH1('HEAD', '/only-post');
         $cMiss = $RunH1('HEAD', '/nope');

         // Router::compile() HTTP/2 streamed Matcher parity for HEAD -> GET
         $Noop = static fn (Request $R, Response $P): Response => $P;
         $StreamGetRouter = new Router;
         $StreamGetRouter->route('/', $Noop, methods: 'GET', stream: true);
         $StreamGetRouter->route('/s-get', $Noop, methods: 'GET', stream: true);
         $StreamGetRouter->route('/s-dyn/:id<int>', $Noop, methods: 'GET', stream: true);
         $StreamGetRouter->route('/s-any', $Noop, stream: true);
         $StreamGetRouter->route('/s-any', $Noop, methods: 'GET', stream: false);
         $StreamGetRouter->route('/s-exp', $Noop, methods: 'GET', stream: true);
         $StreamGetRouter->route('/s-exp', $Noop, methods: 'HEAD', stream: false);
         $StreamGetRouter->warm();

         $CatchShadowRouter = new Router;
         $CatchShadowRouter->route('/buf-static', $Noop, methods: 'GET');
         $CatchShadowRouter->route('/buf-dyn/:id<int>', $Noop, methods: 'GET');
         $CatchShadowRouter->route('/*', $Noop, stream: true);
         $CatchShadowRouter->warm();

         // Static buffered ANY alongside streamed static GET (no dynamic/catch-all):
         // GET wins over method-less on HEAD (explicit HEAD > GET > method-less)
         $StaticAnyShadow = new Router;
         $StaticAnyShadow->route('/s-only', $Noop, methods: 'GET', stream: true);
         $StaticAnyShadow->route('/s-only', $Noop, stream: false);
         $StaticAnyShadow->warm();

         // Item 40 Matcher + Router::compile() topologies:
         // (a) GET /api/usuario/:id + method-less /api/:resto* (both stream polarities)
         $Item40MatcherA = new Router;
         $Item40MatcherA->route('/api/usuario/:id', $Noop, methods: 'GET', stream: true);
         $Item40MatcherA->route('/api/:resto*', $Noop, stream: false);
         $Item40MatcherA->warm();

         $Item40MatcherB = new Router;
         $Item40MatcherB->route('/api/usuario/:id', $Noop, methods: 'GET', stream: false);
         $Item40MatcherB->route('/api/:resto*', $Noop, stream: true);
         $Item40MatcherB->warm();

         // (b) Streamed method-less dynamic overridden by later buffered explicit HEAD
         //     across same bucket, wildcard bucket, and param-first bucket
         $Item40AnyHeadOverride = new Router;
         $Item40AnyHeadOverride->route('/ma/:id', $Noop, stream: true);
         $Item40AnyHeadOverride->route('/ma/:id', $Noop, methods: 'HEAD', stream: false);
         $Item40AnyHeadOverride->route('/maw/:id', $Noop, stream: true);
         $Item40AnyHeadOverride->route('/maw/:path*', $Noop, methods: 'HEAD', stream: false);
         $Item40AnyHeadOverride->route('/map/:id', $Noop, stream: true);
         $Item40AnyHeadOverride->route('/:sec/:id', $Noop, methods: 'HEAD', stream: false);
         $Item40AnyHeadOverride->warm();

         // (c) Method-less dynamic registered BEFORE GET (both stream polarities)
         $Item40AnyBeforeGet = new Router;
         $Item40AnyBeforeGet->route('/abg/:id', $Noop, stream: true);
         $Item40AnyBeforeGet->route('/abg/:id', $Noop, methods: 'GET', stream: false);
         $Item40AnyBeforeGet->route('/abg2/:id', $Noop, stream: false);
         $Item40AnyBeforeGet->route('/abg2/:id', $Noop, methods: 'GET', stream: true);
         $Item40AnyBeforeGet->warm();

         // (d) Root explicit HEAD > GET > method-less in Matcher
         $Item40RootGet = new Router;
         $Item40RootGet->route('/', $Noop, methods: 'GET', stream: true);
         $Item40RootGet->route('/', $Noop, stream: false);
         $Item40RootGet->warm();

         $Item40RootAny = new Router;
         $Item40RootAny->route('/', $Noop, stream: true);
         $Item40RootAny->route('/', $Noop, methods: 'GET', stream: false);
         $Item40RootAny->warm();

         $Item40RootHead = new Router;
         $Item40RootHead->route('/', $Noop, stream: true);
         $Item40RootHead->route('/', $Noop, methods: 'GET', stream: true);
         $Item40RootHead->route('/', $Noop, methods: 'HEAD', stream: false);
         $Item40RootHead->warm();

         // R1-03 isolated Router::compile() pruning mutant killers (one Router per topology):
         // (1) Root streamed GET + buffered HEAD (no agnostic, no dynamic/catch-all)
         $MutantRootHead = new Router;
         $MutantRootHead->route('/', $Noop, methods: 'GET', stream: true);
         $MutantRootHead->route('/', $Noop, methods: 'HEAD', stream: false);
         $MutantRootHead->warm();

         // (2) Static streamed GET + buffered HEAD (no agnostic, no dynamic/catch-all)
         $MutantStaticHead = new Router;
         $MutantStaticHead->route('/static-s', $Noop, methods: 'GET', stream: true);
         $MutantStaticHead->route('/static-s', $Noop, methods: 'HEAD', stream: false);
         $MutantStaticHead->warm();

         // (3) Same bucket ('x', 2): streamed GET / method-less followed by buffered HEAD (no other stream)
         $MutantSameBucketGet = new Router;
         $MutantSameBucketGet->route('/x/:id', $Noop, methods: 'GET', stream: true);
         $MutantSameBucketGet->route('/x/:id', $Noop, methods: 'HEAD', stream: false);
         $MutantSameBucketGet->warm();

         $MutantSameBucketAny = new Router;
         $MutantSameBucketAny->route('/xm/:id', $Noop, stream: true);
         $MutantSameBucketAny->route('/xm/:id', $Noop, methods: 'HEAD', stream: false);
         $MutantSameBucketAny->warm();

         // (4) Literal exact ('x', 2) streamed fallback + literal wildcard ('x', 0) buffered HEAD (no other stream)
         $MutantLitWildHead = new Router;
         $MutantLitWildHead->route('/x/:id', $Noop, methods: 'GET', stream: true);
         $MutantLitWildHead->route('/x/:t*', $Noop, methods: 'HEAD', stream: false);
         $MutantLitWildHead->warm();

         // (5) Literal exact ('x', 2) streamed fallback + param-first wildcard ('', 0) buffered HEAD (no other stream)
         $MutantParamWildHead = new Router;
         $MutantParamWildHead->route('/x/:id', $Noop, methods: 'GET', stream: true);
         $MutantParamWildHead->route('/:p*', $Noop, methods: 'HEAD', stream: false);
         $MutantParamWildHead->warm();

         // (6) Literal wildcard ('x', 0) streamed fallback + param-first exact ('', 2) buffered HEAD (no other stream)
         $MutantParamExactHead = new Router;
         $MutantParamExactHead->route('/x/:t*', $Noop, methods: 'GET', stream: true);
         $MutantParamExactHead->route('/:a/:b', $Noop, methods: 'HEAD', stream: false);
         $MutantParamExactHead->warm();

         // (7) R1-01 compile() keep-loop & narrowing:
         //     (7a) buffered GET -> buffered [GET, HEAD] -> streamed HEAD (buffered GET disables [GET, HEAD] so streamed HEAD wins!)
         $MutantR101Chain = new Router;
         $MutantR101Chain->route('/r1/:id', $Noop, methods: 'GET', stream: false);
         $MutantR101Chain->route('/r1/:id', $Noop, methods: ['GET', 'HEAD'], stream: false);
         $MutantR101Chain->route('/r1/:id', $Noop, methods: 'HEAD', stream: true);
         $MutantR101Chain->warm();

         //     (7b) method-less / GET ahead of [GET, HEAD] (both polarities — [GET, HEAD] never overrides fallback)
         $MutantR101NoOverrideA = new Router;
         $MutantR101NoOverrideA->route('/r2/:id', $Noop, stream: false);
         $MutantR101NoOverrideA->route('/r2/:id', $Noop, methods: ['GET', 'HEAD'], stream: true);
         $MutantR101NoOverrideA->warm();

         $MutantR101NoOverrideB = new Router;
         $MutantR101NoOverrideB->route('/r3/:id', $Noop, stream: true);
         $MutantR101NoOverrideB->route('/r3/:id', $Noop, methods: ['GET', 'HEAD'], stream: false);
         $MutantR101NoOverrideB->warm();

         // Slot-count invariance check (Router: 31 backed / 1 virtual, Matcher: 5 backed / 0 virtual)
         /** @var Closure(class-string): array{0: int, 1: int} $CountSlots */
         $CountSlots = static function (string $class): array {
            $Class = new ReflectionClass($class);
            $backed = 0;
            $virtual = 0;
            foreach ($Class->getProperties() as $Prop) {
               if ($Prop->isStatic()) {
                  continue;
               }
               if ($Prop->isVirtual()) {
                  $virtual++;
               }
               else {
                  $backed++;
               }
            }

            return [$backed, $virtual];
         };
         $routerSlots = $CountSlots(Router::class);
         $matcherSlots = $CountSlots(Matcher::class);

         // M11: Dynamic explicit HEAD / method-less AFTER streamed GET (same bucket, wildcard bucket, param-first bucket)
         $DynHeadOverride = new Router;
         $DynHeadOverride->route('/ov/:id', $Noop, methods: 'GET', stream: true);
         $DynHeadOverride->route('/ov/:id', $Noop, methods: 'HEAD', stream: false);
         $DynHeadOverride->route('/ovw/:id', $Noop, methods: 'GET', stream: true);
         $DynHeadOverride->route('/ovw/:path*', $Noop, methods: 'HEAD', stream: false);
         $DynHeadOverride->route('/ovp/:id', $Noop, methods: 'GET', stream: true);
         $DynHeadOverride->route('/:sec/:id', $Noop, methods: 'HEAD', stream: false);
         $DynHeadOverride->warm();

         // M12a: Buffered HEAD ahead of streamed param-first GET and streamed literal catch-all GET
         $HeadAheadStreamGet = new Router;
         $HeadAheadStreamGet->route('/files/:id', $Noop, methods: 'HEAD', stream: false);
         $HeadAheadStreamGet->route('/:a/:b', $Noop, methods: 'GET', stream: true);
         $HeadAheadStreamGet->route('/sub/:id', $Noop, methods: 'HEAD', stream: false);
         $HeadAheadStreamGet->route('/sub/:path*', $Noop, methods: 'GET', stream: true);
         $HeadAheadStreamGet->warm();

         // T1a–T3b exact Matcher vs Router::resolve() dynamic HEAD->GET parity topologies
         $T1a = new Router;
         $T1a->route('/api/upload/:id<int>', $Noop, methods: 'GET', stream: true);
         $T1a->route('/api/ping/:name', $Noop, stream: false);
         $T1a->warm();

         $T1b = new Router;
         $T1b->route('/api/items/:id<int>', $Noop, methods: 'GET', stream: false);
         $T1b->route('/api/ping/:name', $Noop, stream: false);
         $T1b->route('/*', $Noop, stream: true);
         $T1b->warm();

         $T2a = new Router;
         $T2a->route('/files/:id<int>', $Noop, methods: 'GET', stream: true);
         $T2a->route('/:lang/about', $Noop, stream: false);
         $T2a->warm();

         $T2b = new Router;
         $T2b->route('/users/:id<int>', $Noop, methods: 'GET', stream: false);
         $T2b->route('/:lang/about', $Noop, stream: false);
         $T2b->route('/*', $Noop, stream: true);
         $T2b->warm();

         $T3a = new Router;
         $T3a->route('/items/:id<int>', $Noop, methods: 'GET', stream: true);
         $T3a->route('/items/:slug<alpha>', $Noop, methods: 'HEAD', stream: false);
         $T3a->warm();

         $T3b = new Router;
         $T3b->route('/items/:id<int>', $Noop, methods: 'GET', stream: false);
         $T3b->route('/items/:slug<alpha>', $Noop, methods: 'HEAD', stream: false);
         $T3b->route('/*', $Noop, stream: true);
         $T3b->warm();

         // Live HTTP/2 proof: T1b buffered GET reading $Req->Body->raw (no 500) + 413 on CL > maxBodySize
         // AND T2b param-first /:lang/about + 413 AND T1a streamed GET dispatches at HEADERS without END_STREAM
         Request::$maxBodySize = 1024;
         Request::$maxFileSize = 1024;
         Request::$maxStreamBodySize = 0;

         $LiveT1b = new Router;
         $LiveT1b->route('/api/items/:id<int>', static function (Request $R, Response $P) use ($LiveT1b): Response {
            $rawLen = strlen($R->Body->raw);
            return $P->send("item:{$LiveT1b->Route->Params->id}:{$rawLen}");
         }, methods: 'GET', stream: false);
         $LiveT1b->route('/api/ping/:name', static fn (Request $R, Response $P): Response => $P->send('pong'));
         $LiveT1b->route('/*', static fn (Request $R, Response $P): Response => $P(code: 404, body: 'miss'), stream: true);
         $LiveT1b->warm();
         HTTP_Server_CLI::$Router = $LiveT1b;
         $WPI->Router = $LiveT1b;
         HTTP_Server_CLI::$Response = new Response;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = static fn (Request $R, Response $P, Router $Rt): mixed => null;
         Decoder_HTTP2::$Streamed = $LiveT1b->Streamed;
         $h2T1b = $RunH2([
            ['HEAD', '/api/items/42'],
            ['HEAD', '/api/items/42', [['content-length', '4096']], true, str_repeat('A', 4096)],
         ]);

         $LiveT2b = new Router;
         $LiveT2b->route('/users/:id<int>', static fn (Request $R, Response $P): Response => $P->send("user:{$LiveT2b->Route->Params->id}"), methods: 'GET', stream: false);
         $LiveT2b->route('/:lang/about', static fn (Request $R, Response $P): Response => $P->send('about'));
         $LiveT2b->route('/*', static fn (Request $R, Response $P): Response => $P(code: 404, body: 'miss'), stream: true);
         $LiveT2b->warm();
         HTTP_Server_CLI::$Router = $LiveT2b;
         $WPI->Router = $LiveT2b;
         HTTP_Server_CLI::$Response = new Response;
         Decoder_HTTP2::$Streamed = $LiveT2b->Streamed;
         $h2T2b = $RunH2([
            ['HEAD', '/users/7'],
            ['HEAD', '/users/7', [['content-length', '4096']], true, str_repeat('A', 4096)],
         ]);

         $t1aStreamingSeen = false;
         $LiveT1a = new Router;
         $LiveT1a->route('/api/upload/:id<int>', static function (Request $R, Response $P) use (&$t1aStreamingSeen): Response {
            $t1aStreamingSeen = $R->Body->streaming;
            return $P->send('streamed-ok');
         }, methods: 'GET', stream: true);
         $LiveT1a->route('/api/ping/:name', static fn (Request $R, Response $P): Response => $P->send('pong'));
         $LiveT1a->warm();
         HTTP_Server_CLI::$Router = $LiveT1a;
         $WPI->Router = $LiveT1a;
         HTTP_Server_CLI::$Response = new Response;
         Decoder_HTTP2::$Streamed = $LiveT1a->Streamed;
         $h2T1a = $RunH2([
            ['HEAD', '/api/upload/9', [], false],
         ]);

         Request::$maxBodySize = $oldMaxBodySize;
         Request::$maxFileSize = $oldMaxFileSize;
         Request::$maxStreamBodySize = $oldMaxStreamBodySize;
         Decoder_HTTP2::$Streamed = null;

         yield new Assertion(
            description: 'HEAD -> GET beats /* catch-all, Router::compile() + Matcher::match() maintain exact two-pass HEAD->GET parity across T1a–T3b, M11, M12a, and live HTTP/2 enforces 413/stream:true cleanly',
         )
            ->expect([
               'catch_static' => $cStatic['code'] === 200 && $cStatic['cl'] === 8 && $cStatic['body'] === '',
               'catch_dyn' => $cDyn['code'] === 200 && $cDyn['cl'] === 5 && $cDyn['body'] === '',
               'catch_post' => $cPost['code'] === 404 && $cPost['cl'] === 9 && $cPost['body'] === '',
               'catch_miss' => $cMiss['code'] === 404 && $cMiss['cl'] === 9 && $cMiss['body'] === '',
               'matcher_root' => $StreamGetRouter->Streamed !== null && $StreamGetRouter->Streamed->match('HEAD', '/') === true,
               'matcher_static' => $StreamGetRouter->Streamed !== null && $StreamGetRouter->Streamed->match('HEAD', '/s-get') === true && $StreamGetRouter->Streamed->match('POST', '/s-get') === false,
               'matcher_dyn' => $StreamGetRouter->Streamed !== null && $StreamGetRouter->Streamed->match('HEAD', '/s-dyn/7') === true && $StreamGetRouter->Streamed->match('POST', '/s-dyn/7') === false,
               'matcher_get_beats_any' => $StreamGetRouter->Streamed !== null && $StreamGetRouter->Streamed->match('HEAD', '/s-any') === false && $StreamGetRouter->Streamed->match('GET', '/s-any') === false && $StreamGetRouter->Streamed->match('POST', '/s-any') === true,
               'matcher_exp_wins' => $StreamGetRouter->Streamed !== null && $StreamGetRouter->Streamed->match('HEAD', '/s-exp') === false && $StreamGetRouter->Streamed->match('GET', '/s-exp') === true,
               'matcher_static_get_beats_any' => $StaticAnyShadow->Streamed !== null && $StaticAnyShadow->Streamed->match('HEAD', '/s-only') === true && $StaticAnyShadow->Streamed->match('GET', '/s-only') === true && $StaticAnyShadow->Streamed->match('POST', '/s-only') === false,
               'matcher_item40_a' => $Item40MatcherA->Streamed !== null
                  && $Item40MatcherA->Streamed->match('HEAD', '/api/usuario/7') === true
                  && $Item40MatcherA->Streamed->match('HEAD', '/api/nada') === false
                  && $Item40MatcherA->Streamed->match('POST', '/api/usuario/7') === false,
               'matcher_item40_b' => $Item40MatcherB->Streamed !== null
                  && $Item40MatcherB->Streamed->match('HEAD', '/api/usuario/7') === false
                  && $Item40MatcherB->Streamed->match('HEAD', '/api/nada') === true
                  && $Item40MatcherB->Streamed->match('POST', '/api/usuario/7') === true,
               'matcher_item40_any_head_override' => $Item40AnyHeadOverride->Streamed !== null
                  && $Item40AnyHeadOverride->Streamed->match('GET', '/ma/1') === true
                  && $Item40AnyHeadOverride->Streamed->match('HEAD', '/ma/1') === false
                  && $Item40AnyHeadOverride->Streamed->match('GET', '/maw/1') === true
                  && $Item40AnyHeadOverride->Streamed->match('HEAD', '/maw/1') === false
                  && $Item40AnyHeadOverride->Streamed->match('GET', '/map/1') === true
                  && $Item40AnyHeadOverride->Streamed->match('HEAD', '/map/1') === false,
               'matcher_item40_any_before_get' => $Item40AnyBeforeGet->Streamed !== null
                  && $Item40AnyBeforeGet->Streamed->match('GET', '/abg/7') === true
                  && $Item40AnyBeforeGet->Streamed->match('HEAD', '/abg/7') === true
                  && $Item40AnyBeforeGet->Streamed->match('GET', '/abg2/7') === false
                  && $Item40AnyBeforeGet->Streamed->match('HEAD', '/abg2/7') === false,
               'matcher_item40_root' => $Item40RootGet->Streamed !== null
                  && $Item40RootGet->Streamed->match('HEAD', '/') === true
                  && $Item40RootGet->Streamed->match('POST', '/') === false
                  && $Item40RootAny->Streamed !== null
                  && $Item40RootAny->Streamed->match('HEAD', '/') === false
                  && $Item40RootAny->Streamed->match('GET', '/') === false
                  && $Item40RootAny->Streamed->match('POST', '/') === true
                  && $Item40RootHead->Streamed !== null
                  && $Item40RootHead->Streamed->match('HEAD', '/') === false
                  && $Item40RootHead->Streamed->match('GET', '/') === true,
               'mutant_r103_root_head' => $MutantRootHead->Streamed !== null
                  && $MutantRootHead->Streamed->match('HEAD', '/') === false
                  && $MutantRootHead->Streamed->match('GET', '/') === true,
               'mutant_r103_static_head' => $MutantStaticHead->Streamed !== null
                  && $MutantStaticHead->Streamed->match('HEAD', '/static-s') === false
                  && $MutantStaticHead->Streamed->match('GET', '/static-s') === true,
               'mutant_r103_same_bucket' => $MutantSameBucketGet->Streamed !== null
                  && $MutantSameBucketGet->Streamed->match('HEAD', '/x/1') === false
                  && $MutantSameBucketGet->Streamed->match('GET', '/x/1') === true
                  && $MutantSameBucketAny->Streamed !== null
                  && $MutantSameBucketAny->Streamed->match('HEAD', '/xm/1') === false
                  && $MutantSameBucketAny->Streamed->match('GET', '/xm/1') === true,
               'mutant_r103_lit_wild_head' => $MutantLitWildHead->Streamed !== null
                  && $MutantLitWildHead->Streamed->match('HEAD', '/x/1') === false
                  && $MutantLitWildHead->Streamed->match('GET', '/x/1') === true,
               'mutant_r103_param_wild_head' => $MutantParamWildHead->Streamed !== null
                  && $MutantParamWildHead->Streamed->match('HEAD', '/x/1') === false
                  && $MutantParamWildHead->Streamed->match('GET', '/x/1') === true,
               'mutant_r103_param_exact_head' => $MutantParamExactHead->Streamed !== null
                  && $MutantParamExactHead->Streamed->match('HEAD', '/x/1') === false
                  && $MutantParamExactHead->Streamed->match('GET', '/x/1') === true
                  && $MutantParamExactHead->Streamed->match('HEAD', '/x/1/2') === true,
               'mutant_r101_compile_chain' => $MutantR101Chain->Streamed !== null
                  && $MutantR101Chain->Streamed->match('HEAD', '/r1/1') === true
                  && $MutantR101Chain->Streamed->match('GET', '/r1/1') === false
                  && $MutantR101NoOverrideA->Streamed !== null
                  && $MutantR101NoOverrideA->Streamed->match('HEAD', '/r2/1') === false
                  && $MutantR101NoOverrideA->Streamed->match('GET', '/r2/1') === false
                  && $MutantR101NoOverrideB->Streamed !== null
                  && $MutantR101NoOverrideB->Streamed->match('HEAD', '/r3/1') === true
                  && $MutantR101NoOverrideB->Streamed->match('GET', '/r3/1') === true,
               'slot_invariance' => $routerSlots === [31, 1] && $matcherSlots === [5, 0],
               'matcher_shadow_static' => $CatchShadowRouter->Streamed !== null && $CatchShadowRouter->Streamed->match('HEAD', '/buf-static') === false && $CatchShadowRouter->Streamed->match('POST', '/buf-static') === true,
               'matcher_shadow_dyn' => $CatchShadowRouter->Streamed !== null && $CatchShadowRouter->Streamed->match('HEAD', '/buf-dyn/7') === false && $CatchShadowRouter->Streamed->match('HEAD', '/other') === true,
               'm11_dyn_head_overrides_get' => $DynHeadOverride->Streamed !== null
                  && $DynHeadOverride->Streamed->match('GET', '/ov/1') === true
                  && $DynHeadOverride->Streamed->match('HEAD', '/ov/1') === false
                  && $DynHeadOverride->Streamed->match('GET', '/ovw/1') === true
                  && $DynHeadOverride->Streamed->match('HEAD', '/ovw/1') === false
                  && $DynHeadOverride->Streamed->match('GET', '/ovp/1') === true
                  && $DynHeadOverride->Streamed->match('HEAD', '/ovp/1') === false,
               'm12a_head_ahead_of_streamed_get' => $HeadAheadStreamGet->Streamed !== null
                  && $HeadAheadStreamGet->Streamed->match('HEAD', '/files/42') === false
                  && $HeadAheadStreamGet->Streamed->match('HEAD', '/other/42') === true
                  && $HeadAheadStreamGet->Streamed->match('HEAD', '/sub/42') === false
                  && $HeadAheadStreamGet->Streamed->match('HEAD', '/sub/a/b') === true,
               't1a_parity' => $T1a->Streamed !== null && $T1a->Streamed->match('HEAD', '/api/upload/42') === true && $T1a->Streamed->match('HEAD', '/api/ping/ok') === false,
               't1b_parity' => $T1b->Streamed !== null && $T1b->Streamed->match('HEAD', '/api/items/42') === false && $T1b->Streamed->match('POST', '/api/items/42') === true && $T1b->Streamed->match('HEAD', '/unknown') === true,
               't2a_parity' => $T2a->Streamed !== null && $T2a->Streamed->match('HEAD', '/files/42') === true && $T2a->Streamed->match('HEAD', '/en/about') === false,
               't2b_parity' => $T2b->Streamed !== null && $T2b->Streamed->match('HEAD', '/users/42') === false && $T2b->Streamed->match('HEAD', '/en/about') === false && $T2b->Streamed->match('HEAD', '/nope') === true,
               't3a_parity' => $T3a->Streamed !== null && $T3a->Streamed->match('HEAD', '/items/123') === true && $T3a->Streamed->match('HEAD', '/items/abc') === false,
               't3b_parity' => $T3b->Streamed !== null && $T3b->Streamed->match('HEAD', '/items/123') === false && $T3b->Streamed->match('HEAD', '/items/abc') === false && $T3b->Streamed->match('HEAD', '/other') === true,
               'live_h2_t1b_no500_and_413' => ($h2T1b[0]['code'] ?? 0) === 200 && ($h2T1b[0]['headers']['content-length'] ?? '') === '9' && ($h2T1b[1]['code'] ?? 0) === 413,
               'live_h2_t2b_no500_and_413' => ($h2T2b[0]['code'] ?? 0) === 200 && ($h2T2b[0]['headers']['content-length'] ?? '') === '6' && ($h2T2b[1]['code'] ?? 0) === 413,
               'live_h2_t1a_early_stream' => ($h2T1a[0]['code'] ?? 0) === 200 && $t1aStreamingSeen === true,
            ])
            ->to->be([
               'catch_static' => true,
               'catch_dyn' => true,
               'catch_post' => true,
               'catch_miss' => true,
               'matcher_root' => true,
               'matcher_static' => true,
               'matcher_dyn' => true,
               'matcher_get_beats_any' => true,
               'matcher_exp_wins' => true,
               'matcher_static_get_beats_any' => true,
               'matcher_item40_a' => true,
               'matcher_item40_b' => true,
               'matcher_item40_any_head_override' => true,
               'matcher_item40_any_before_get' => true,
               'matcher_item40_root' => true,
               'mutant_r103_root_head' => true,
               'mutant_r103_static_head' => true,
               'mutant_r103_same_bucket' => true,
               'mutant_r103_lit_wild_head' => true,
               'mutant_r103_param_wild_head' => true,
               'mutant_r103_param_exact_head' => true,
               'mutant_r101_compile_chain' => true,
               'slot_invariance' => true,
               'matcher_shadow_static' => true,
               'matcher_shadow_dyn' => true,
               'm11_dyn_head_overrides_get' => true,
               'm12a_head_ahead_of_streamed_get' => true,
               't1a_parity' => true,
               't1b_parity' => true,
               't2a_parity' => true,
               't2b_parity' => true,
               't3a_parity' => true,
               't3b_parity' => true,
               'live_h2_t1b_no500_and_413' => true,
               'live_h2_t2b_no500_and_413' => true,
               'live_h2_t1a_early_stream' => true,
            ])
            ->assert();

         // =================================================================
         // # 2. Item 17 — 404 Detection Case A (RequestId + direct-return first)
         //      and Case B ($Response(code: 200) without return), HTTP/1.1 & HTTP/2
         // =================================================================
         $HybridHandler = static function (Request $Req, Response $Res, Router $Rt): mixed {
            if ($Req->URI === '/ping') {
               return $Res->send("pong\n");
            }
            if ($Req->URI === '/aviso') {
               $Res(code: 200);
            }
            else if ($Req->URI === '/aviso-default') {
               $Res();
            }
            else if ($Req->URI === '/aviso-code') {
               $Res->code(200);
            }
            else if ($Req->URI === '/aviso-append') {
               $Res->append('line');
            }
            else if ($Req->URI === '/overwrite-rid') {
               $Res->Header->set('X-Request-Id', 'overridden-by-handler');
            }
            else if ($Req->URI === '/hdr-queue') {
               $Res->Header->queue('Set-Cookie', 'k=v');
            }
            else if ($Req->URI === '/hdr-prepare') {
               $Res->Header->prepare(['X-Prep' => '1']);
            }
            else if ($Req->URI === '/hdr-type') {
               $Res->Header->type = 'application/json';
            }
            else if ($Req->URI === '/hdr-remove') {
               $Res->Header->remove('Server');
            }
            else if ($Req->URI === '/hint-early') {
               $Res->hint('</app.css>; rel=preload; as=style');
            }
            else if ($Req->URI === '/bad-code-caught') {
               try {
                  $Res(code: 100);
               }
               catch (InvalidArgumentException) {
                  // ignored — invalid call must NOT mark Response as touched
               }
            }
            $Rt->intercept(new SecureHeaders);
            $Rt->route('/a', static fn (Request $R, Response $P): Response => $P->send("a\n"), 'GET');

            return null;
         };

         // 2A. Global RequestId middleware on HTTP/1.1 — first req direct-returns /ping, then /nada must STILL be 404!
         HTTP_Server_CLI::$Router = new Router;
         HTTP_Server_CLI::$Response = new Response;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Middlewares->pipe(new RequestId);
         SAPI::$Handler = $HybridHandler;

         $m1Ping = $RunH1('GET', '/ping', ['X-Request-Id' => 'rid-1']);
         $m1Nada1 = $RunH1('GET', '/nada', ['X-Request-Id' => 'rid-2']);
         $m1Nada2 = $RunH1('GET', '/nada', ['X-Request-Id' => 'rid-3']);
         $m1Aviso = $RunH1('GET', '/aviso', ['X-Request-Id' => 'rid-4']);
         $m1AvisoDef = $RunH1('GET', '/aviso-default', ['X-Request-Id' => 'rid-5']);
         $m1AvisoCode = $RunH1('GET', '/aviso-code', ['X-Request-Id' => 'rid-6']);
         $m1AvisoApp = $RunH1('GET', '/aviso-append', ['X-Request-Id' => 'rid-7']);
         $m1Overwrite = $RunH1('GET', '/overwrite-rid', ['X-Request-Id' => 'rid-8']);
         $m1HdrQueue = $RunH1('GET', '/hdr-queue', ['X-Request-Id' => 'rid-8b']);
         $m1HdrPrep = $RunH1('GET', '/hdr-prepare', ['X-Request-Id' => 'rid-8c']);
         $m1HdrType = $RunH1('GET', '/hdr-type', ['X-Request-Id' => 'rid-8d']);
         $m1HdrRemove = $RunH1('GET', '/hdr-remove', ['X-Request-Id' => 'rid-8e']);
         $m1BadCaught = $RunH1('GET', '/bad-code-caught', ['X-Request-Id' => 'rid-9']);
         $m1After = $RunH1('GET', '/nada', ['X-Request-Id' => 'rid-10']);

         // 2B. Unmediated (no global middleware) on HTTP/1.1
         HTTP_Server_CLI::$Router = new Router;
         HTTP_Server_CLI::$Response = new Response;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = $HybridHandler;

         $u1Ping = $RunH1('GET', '/ping');
         $u1Nada1 = $RunH1('GET', '/nada');
         $u1Nada2 = $RunH1('GET', '/nada');
         $u1Aviso = $RunH1('GET', '/aviso');
         $u1AvisoDef = $RunH1('GET', '/aviso-default');
         $u1AvisoCode = $RunH1('GET', '/aviso-code');
         $u1HdrSet = $RunH1('GET', '/overwrite-rid');
         $u1HdrQueue = $RunH1('GET', '/hdr-queue');
         $u1HdrType = $RunH1('GET', '/hdr-type');
         $u1BadCaught = $RunH1('GET', '/bad-code-caught');
         $u1After = $RunH1('GET', '/nada');

         // 2C. Custom global middleware calling $Response(headers: [...]) BEFORE $Next (increments $touches before handler!)
         $PreInvokeMw = new class implements Middleware {
            public function process (object $Request, object $Response, Closure $Next): object
            {
               /** @var Response $Response */
               $Response(headers: ['X-Pre-Invoke' => 'yes']);

               return $Next($Request, $Response);
            }
         };
         HTTP_Server_CLI::$Router = new Router;
         HTTP_Server_CLI::$Response = new Response;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Middlewares->pipe($PreInvokeMw);
         SAPI::$Handler = $HybridHandler;

         $p1Ping = $RunH1('GET', '/ping');
         $p1Nada = $RunH1('GET', '/nada');
         $p1Aviso = $RunH1('GET', '/aviso');
         $p1Nada2 = $RunH1('GET', '/nada');

         yield new Assertion(
            description: 'HTTP/1.1 Item 17 Case A & B: first miss after direct-return /ping with RequestId returns 404 + intercept(), $Response(code: 200)/code(200)/overwrite stay 200, invalid caught call stays 404, and pre-handler __invoke() middleware never masks 404',
         )
            ->expect([
               'med_ping' => $m1Ping['code'] === 200 && $m1Ping['body'] === "pong\n" && str_contains($m1Ping['raw'], 'X-Request-Id: rid-1'),
               'med_nada1' => $m1Nada1['code'] === 404 && str_contains($m1Nada1['raw'], 'X-Request-Id: rid-2') && str_contains($m1Nada1['raw'], 'X-Frame-Options: SAMEORIGIN'),
               'med_nada2' => $m1Nada2['code'] === 404 && str_contains($m1Nada2['raw'], 'X-Request-Id: rid-3') && str_contains($m1Nada2['raw'], 'X-Frame-Options: SAMEORIGIN'),
               'med_aviso' => $m1Aviso['code'] === 200 && $m1Aviso['body'] === '' && str_contains($m1Aviso['raw'], 'X-Request-Id: rid-4'),
               'med_aviso_def' => $m1AvisoDef['code'] === 200 && $m1AvisoDef['body'] === '',
               'med_aviso_code' => $m1AvisoCode['code'] === 200 && $m1AvisoCode['body'] === '',
               'med_aviso_append' => $m1AvisoApp['code'] === 200,
               'med_overwrite' => $m1Overwrite['code'] === 200 && str_contains($m1Overwrite['raw'], 'X-Request-Id: overridden-by-handler'),
               'med_hdr_queue' => $m1HdrQueue['code'] === 200 && str_contains($m1HdrQueue['raw'], 'Set-Cookie: k=v'),
               'med_hdr_prepare' => $m1HdrPrep['code'] === 200 && str_contains($m1HdrPrep['raw'], 'X-Prep: 1'),
               'med_hdr_type' => $m1HdrType['code'] === 200 && str_contains($m1HdrType['raw'], 'Content-Type: application/json'),
               'med_hdr_remove' => $m1HdrRemove['code'] === 200,
               'med_bad_caught_404' => $m1BadCaught['code'] === 404 && str_contains($m1BadCaught['raw'], 'X-Frame-Options: SAMEORIGIN'),
               'med_after_404' => $m1After['code'] === 404 && str_contains($m1After['raw'], 'X-Frame-Options: SAMEORIGIN'),
               'unmed_ping' => $u1Ping['code'] === 200 && $u1Ping['body'] === "pong\n",
               'unmed_nada1' => $u1Nada1['code'] === 404 && str_contains($u1Nada1['raw'], 'X-Frame-Options: SAMEORIGIN'),
               'unmed_nada2' => $u1Nada2['code'] === 404 && str_contains($u1Nada2['raw'], 'X-Frame-Options: SAMEORIGIN'),
               'unmed_aviso' => $u1Aviso['code'] === 200 && $u1Aviso['body'] === '',
               'unmed_aviso_def' => $u1AvisoDef['code'] === 200 && $u1AvisoDef['body'] === '',
               'unmed_aviso_code' => $u1AvisoCode['code'] === 200 && $u1AvisoCode['body'] === '',
               'unmed_hdr_set' => $u1HdrSet['code'] === 200 && str_contains($u1HdrSet['raw'], 'X-Request-Id: overridden-by-handler'),
               'unmed_hdr_queue' => $u1HdrQueue['code'] === 200 && str_contains($u1HdrQueue['raw'], 'Set-Cookie: k=v'),
               'unmed_hdr_type' => $u1HdrType['code'] === 200 && str_contains($u1HdrType['raw'], 'Content-Type: application/json'),
               'unmed_bad_caught_404' => $u1BadCaught['code'] === 404,
               'unmed_after_404' => $u1After['code'] === 404,
               'pre_ping' => $p1Ping['code'] === 200,
               'pre_nada_404' => $p1Nada['code'] === 404 && str_contains($p1Nada['raw'], 'X-Pre-Invoke: yes') && str_contains($p1Nada['raw'], 'X-Frame-Options: SAMEORIGIN'),
               'pre_aviso_200' => $p1Aviso['code'] === 200 && str_contains($p1Aviso['raw'], 'X-Pre-Invoke: yes'),
               'pre_nada2_404' => $p1Nada2['code'] === 404 && str_contains($p1Nada2['raw'], 'X-Pre-Invoke: yes'),
            ])
            ->to->be([
               'med_ping' => true,
               'med_nada1' => true,
               'med_nada2' => true,
               'med_aviso' => true,
               'med_aviso_def' => true,
               'med_aviso_code' => true,
               'med_aviso_append' => true,
               'med_overwrite' => true,
               'med_hdr_queue' => true,
               'med_hdr_prepare' => true,
               'med_hdr_type' => true,
               'med_hdr_remove' => true,
               'med_bad_caught_404' => true,
               'med_after_404' => true,
               'unmed_ping' => true,
               'unmed_nada1' => true,
               'unmed_nada2' => true,
               'unmed_aviso' => true,
               'unmed_aviso_def' => true,
               'unmed_aviso_code' => true,
               'unmed_hdr_set' => true,
               'unmed_hdr_queue' => true,
               'unmed_hdr_type' => true,
               'unmed_bad_caught_404' => true,
               'unmed_after_404' => true,
               'pre_ping' => true,
               'pre_nada_404' => true,
               'pre_aviso_200' => true,
               'pre_nada2_404' => true,
            ])
            ->assert();

         // 2D. HTTP/2 Item 17 Case A & B — both with RequestId and without across sequential streams
         HTTP_Server_CLI::$Router = new Router;
         HTTP_Server_CLI::$Response = new Response;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Middlewares->pipe(new RequestId);
         SAPI::$Handler = $HybridHandler;
         $h2Med = $RunH2([
            ['GET', '/ping', [['x-request-id', 'h2-1']]],
            ['GET', '/nada', [['x-request-id', 'h2-2']]],
            ['GET', '/nada', [['x-request-id', 'h2-3']]],
            ['GET', '/aviso', [['x-request-id', 'h2-4']]],
            ['GET', '/hint-early', [['x-request-id', 'h2-4h']]],
            ['GET', '/nada', [['x-request-id', 'h2-4n']]],
            ['GET', '/a', [['x-request-id', 'h2-5']]],
         ]);

         HTTP_Server_CLI::$Router = new Router;
         HTTP_Server_CLI::$Response = new Response;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = $HybridHandler;
         $h2Unmed = $RunH2([
            ['GET', '/ping'],
            ['GET', '/nada'],
            ['GET', '/nada'],
            ['GET', '/aviso'],
            ['GET', '/hint-early'],
            ['GET', '/nada'],
            ['GET', '/a'],
         ]);

         yield new Assertion(
            description: 'HTTP/2 Item 17 Case A & B and Response::hint() ([103, 200]) pass across sequential streams both with RequestId and unmediated',
         )
            ->expect([
               'med_codes' => [
                  $h2Med[0]['code'] ?? 0,
                  $h2Med[1]['code'] ?? 0,
                  $h2Med[2]['code'] ?? 0,
                  $h2Med[3]['code'] ?? 0,
                  $h2Med[5]['code'] ?? 0,
                  $h2Med[6]['code'] ?? 0,
               ],
               'med_hint_statuses' => $h2Med[4]['statuses'] ?? [],
               'med_nada1_xfo' => ($h2Med[1]['headers']['x-frame-options'] ?? '') === 'SAMEORIGIN' && ($h2Med[1]['headers']['x-request-id'] ?? '') === 'h2-2',
               'med_aviso_rid' => ($h2Med[3]['headers']['x-request-id'] ?? '') === 'h2-4' && ($h2Med[3]['data'] ?? null) === '',
               'unmed_codes' => [
                  $h2Unmed[0]['code'] ?? 0,
                  $h2Unmed[1]['code'] ?? 0,
                  $h2Unmed[2]['code'] ?? 0,
                  $h2Unmed[3]['code'] ?? 0,
                  $h2Unmed[5]['code'] ?? 0,
                  $h2Unmed[6]['code'] ?? 0,
               ],
               'unmed_hint_statuses' => $h2Unmed[4]['statuses'] ?? [],
               'unmed_nada1_xfo' => ($h2Unmed[1]['headers']['x-frame-options'] ?? '') === 'SAMEORIGIN',
            ])
            ->to->be([
               'med_codes' => [200, 404, 404, 200, 404, 200],
               'med_hint_statuses' => [103, 200],
               'med_nada1_xfo' => true,
               'med_aviso_rid' => true,
               'unmed_codes' => [200, 404, 404, 200, 404, 200],
               'unmed_hint_statuses' => [103, 200],
               'unmed_nada1_xfo' => true,
            ])
            ->assert();

         // 2E. Encoder_Testing Case A & Case B parity (unmediated and mediated with RequestId)
         $NoopReq = static fn (): string => '';
         $NoopTest = static fn (): true => true;
         SAPI::$Tests = [
            HTTP_Server_CLI::class => [
               0 => new HTTPTest(response: $HybridHandler, test: $NoopTest, request: $NoopReq),
               1 => new HTTPTest(response: $HybridHandler, test: $NoopTest, request: $NoopReq, middlewares: [new RequestId]),
            ],
         ];
         $RunTesting = static function (string $URI, int $testIdx) use ($MakeConn): array {
            [$Conn] = $MakeConn();
            $lines = "GET {$URI} HTTP/1.1\r\nHost: localhost\r\nX-Bootgly-Test: {$testIdx}\r\n\r\n";
            HTTP_Server_CLI::$Request = new Request;
            HTTP_Server_CLI::$Decoder = new Decoder_;
            HTTP_Server_CLI::$Request->decode($Conn, $lines, strlen($lines));
            $len = null;
            $raw = Encoder_Testing::encode($Conn, $len);
            $sep = strpos($raw, "\r\n\r\n");
            $head = $sep !== false ? substr($raw, 0, $sep) : $raw;
            $code = preg_match('/\AHTTP\/1\.1 ([0-9]{3})\b/', $head, $m) === 1 ? (int) $m[1] : 0;

            return [
               'code' => $code,
               'xfo' => str_contains($head, 'X-Frame-Options: SAMEORIGIN'),
               'rid' => str_contains($head, 'X-Request-Id:'),
            ];
         };
         HTTP_Server_CLI::$Response = new Response;
         $etUnmedPing = $RunTesting('/ping', 0);
         $etUnmedNada = $RunTesting('/nada', 0);
         $etUnmedAviso = $RunTesting('/aviso', 0);
         $etUnmedCode = $RunTesting('/aviso-code', 0);
         $etUnmedApp = $RunTesting('/aviso-append', 0);
         $etMedPing = $RunTesting('/ping', 1);
         $etMedNada = $RunTesting('/nada', 1);
         $etMedAviso = $RunTesting('/aviso', 1);
         $etMedCode = $RunTesting('/aviso-code', 1);
         $etMedApp = $RunTesting('/aviso-append', 1);
         SAPI::$Tests = $oldTests ?? [];
         SAPI::$Middlewares = new Middlewares;

         yield new Assertion(
            description: 'Encoder_Testing preserves Item 17 Case A & Case B parity (unmediated and mediated with RequestId)',
         )
            ->expect([
               'unmed' => [
                  $etUnmedPing['code'],
                  $etUnmedNada['code'],
                  $etUnmedNada['xfo'],
                  $etUnmedAviso['code'],
                  $etUnmedCode['code'],
                  $etUnmedApp['code'],
               ],
               'med' => [
                  $etMedPing['code'],
                  $etMedNada['code'],
                  $etMedNada['xfo'] && $etMedNada['rid'],
                  $etMedAviso['code'] === 200 && $etMedAviso['rid'],
                  $etMedCode['code'],
                  $etMedApp['code'],
               ],
            ])
            ->to->be([
               'unmed' => [200, 404, true, 200, 200, 200],
               'med' => [200, 404, true, true, 200, 200],
            ])
            ->assert();

         // 2E. Response::$touches unit contract (initial 0, __invoke/code/append increment, reset clears, asymmetric private(set))
         $Probe = new Response;
         $t0 = $Probe->touches;
         $Probe(code: 200);
         $t1 = $Probe->touches;
         $Probe->code(200);
         $t2 = $Probe->touches;
         $Probe->append('x');
         $t3 = $Probe->touches;
         [$ProbeConn] = $MakeConn();
         $Probe->reset($ProbeConn, new Request);
         $t4 = $Probe->touches;
         $writeBlocked = false;
         try {
            // @phpstan-ignore assign.propertyReadOnly (intentionally verifies public private(set) enforcement at runtime)
            $Probe->touches = 99;
         }
         catch (Error) {
            $writeBlocked = true;
         }
         yield new Assertion(
            description: 'Response::$touches tracks explicit mutations, resets to 0 on reset(), and enforces private(set)',
         )
            ->expect([$t0, $t1, $t2, $t3, $t4, $writeBlocked])
            ->to->be([0, 1, 2, 3, 0, true])
            ->assert();

         // 2F. Item 69 (ENC-21): real View->render() producing empty output without `return` responds 200 (not 404)
         //     across Encoder_ (HTTP/1.1 & HTTP/2, unmediated & RequestId-mediated) and Encoder_Testing, and
         //     Response::reset() clears $Res->source so a subsequent unmatched /nada still returns 404.
         $viewRoot = "{$tempRoot}/view_enc21/";
         mkdir("{$viewRoot}views", 0700, true);
         file_put_contents(
            "{$viewRoot}views/avisos.template.php",
            '<?php foreach ($avisos as $a): ?><?= $a ?><?php endforeach; ?>'
         );
         $viewProbeScript = "{$viewRoot}probe.php";
         $autobootPath = BOOTGLY_ROOT_DIR . 'autoboot.php';
         $autobootExport = var_export($autobootPath, true);
         file_put_contents($viewProbeScript, <<<PHP
<?php
require {$autobootExport};

use const Bootgly\WPI;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Environments;
use Bootgly\API\Projects\Project;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middleware;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame as H2Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RequestId;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\SecureHeaders;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test as HTTPTest;

Display::show(Display::NONE);
define('BOOTGLY_PROJECT', new Project(
   name: 'Enc21Probe',
   boot: static function (): void {},
   exportable: false
));

TCP_Server_CLI::\$context = [];
\$Server = new HTTP_Server_CLI(Modes::Test);
\$Server->configure(new Configs(host: '127.0.0.1', port: 18268, workers: 1));
\$Collection = new Connections(\$Server);
TCP_Server_CLI::\$Event = new Select(\$Collection);
TCP_Server_CLI::\$Decoder = new Decoder_;
TCP_Server_CLI::\$Decoders = [];
TCP_Server_CLI::\$Encoder = new Encoder_;
\$WPI = WPI;
\$WPI->Server = \$Server;
SAPI::\$Environment = Environments::Test;
Catcher::\$Environment = null;
Request::\$allowedHosts = [];
Emitter::\$Instance = new Emitter;

\$portSeq = 57000;
\$MakeConn = static function () use (&\$portSeq): array {
   \$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
   stream_set_blocking(\$pair[0], false);
   stream_set_blocking(\$pair[1], false);
   \$Conn = new Connection(\$pair[0], '127.0.0.1', ++\$portSeq);

   return [\$Conn, \$pair[0], \$pair[1]];
};

\$Handler = static function (Request \$Req, Response \$Res, Router \$Rt): mixed {
   if (\$Req->URI === '/um') {
      \$Res->View->render('avisos', ['avisos' => ['oi']]);
   }
   else if (\$Req->URI === '/avisos') {
      \$Res->View->render('avisos', ['avisos' => []]);
   }
   \$Rt->intercept(new SecureHeaders);
   \$Rt->route('/a', static fn (Request \$R, Response \$P): Response => \$P->send('a'), 'GET');

   return null;
};

\$RunH1 = static function (string \$URI, array \$hdrs = []) use (\$MakeConn): array {
   [\$Conn] = \$MakeConn();
   \$lines = "GET {\$URI} HTTP/1.1\\r\\nHost: localhost\\r\\n";
   foreach (\$hdrs as \$k => \$v) {
      \$lines .= "{\$k}: {\$v}\\r\\n";
   }
   \$lines .= "\\r\\n";
   HTTP_Server_CLI::\$Request = new Request;
   HTTP_Server_CLI::\$Decoder = new Decoder_;
   HTTP_Server_CLI::\$Request->decode(\$Conn, \$lines, strlen(\$lines));
   \$len = null;
   \$raw = Encoder_::encode(\$Conn, \$len);
   \$sep = strpos(\$raw, "\\r\\n\\r\\n");
   \$head = \$sep !== false ? substr(\$raw, 0, \$sep) : \$raw;
   \$body = \$sep !== false ? substr(\$raw, \$sep + 4) : '';
   \$code = preg_match('/\\AHTTP\\/1\\.1 ([0-9]{3})\\b/', \$head, \$m) === 1 ? (int) \$m[1] : 0;

   return [
      'code' => \$code,
      'body' => \$body,
      'xfo' => str_contains(\$head, 'X-Frame-Options: SAMEORIGIN'),
      'rid' => str_contains(\$head, 'X-Request-Id:'),
   ];
};

\$RunH2 = static function (array \$specs) use (\$MakeConn): array {
   [\$Conn, \$Sock, \$Peer] = \$MakeConn();
   \$H2 = new Decoder_HTTP2;
   \$Conn->Decoder = \$H2;
   \$Conn->decoded = \$H2;
   \$wire = HTTP2::PREFACE . H2Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '');
   \$sid = 1;
   foreach (\$specs as \$spec) {
      \$hdrs = [
         [':method', 'GET'],
         [':scheme', 'http'],
         [':path', \$spec[0]],
         [':authority', 'localhost'],
      ];
      foreach (\$spec[1] ?? [] as \$h) {
         \$hdrs[] = \$h;
      }
      \$wire .= H2Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
         \$sid,
         HPACK::encode(\$hdrs)
      );
      \$sid += 2;
   }
   \$total = strlen(\$wire);
   \$off = 0;
   while (\$off < \$total) {
      \$n = @fwrite(\$Peer, substr(\$wire, \$off));
      if (\$n === false || \$n === 0) {
         \$Conn->reading(\$Sock);
         continue;
      }
      \$off += \$n;
   }
   \$Conn->reading(\$Sock);
   \$out = '';
   while ((\$chunk = fread(\$Peer, 65536)) !== false && \$chunk !== '') {
      \$out .= \$chunk;
   }
   \$pos = 0;
   \$len = strlen(\$out);
   \$streams = [];
   \$Hpack = new HPACK;
   while (\$pos + 9 <= \$len) {
      \$fLen = (ord(\$out[\$pos]) << 16) | (ord(\$out[\$pos + 1]) << 8) | ord(\$out[\$pos + 2]);
      \$type = ord(\$out[\$pos + 3]);
      \$id = unpack('N', substr(\$out, \$pos + 5, 4))[1] & 0x7FFFFFFF;
      \$payload = substr(\$out, \$pos + 9, \$fLen);
      \$pos += 9 + \$fLen;
      if (\$type === HTTP2::FRAME_HEADERS && \$id > 0) {
         \$dec = \$Hpack->decode(\$payload, 65536);
         if (is_array(\$dec)) {
            foreach (\$dec as [\$n, \$v]) {
               if (\$n === ':status') {
                  \$streams[\$id]['code'] = (int) \$v;
               }
            }
         }
      }
      else if (\$type === HTTP2::FRAME_DATA && \$id > 0) {
         \$streams[\$id]['body'] = (\$streams[\$id]['body'] ?? '') . \$payload;
      }
   }
   ksort(\$streams);

   return array_values(\$streams);
};

// 1) HTTP/1.1 unmediated
HTTP_Server_CLI::\$Router = new Router;
HTTP_Server_CLI::\$Response = new Response;
\$WPI->Router = HTTP_Server_CLI::\$Router;
SAPI::\$Middlewares = new Middlewares;
SAPI::\$Handler = \$Handler;
\$h1Unmed = [\$RunH1('/um'), \$RunH1('/avisos'), \$RunH1('/nada'), \$RunH1('/a')];

// 2) HTTP/1.1 mediated (RequestId)
HTTP_Server_CLI::\$Router = new Router;
HTTP_Server_CLI::\$Response = new Response;
\$WPI->Router = HTTP_Server_CLI::\$Router;
SAPI::\$Middlewares = new Middlewares;
SAPI::\$Middlewares->pipe(new RequestId);
SAPI::\$Handler = \$Handler;
\$h1Med = [
   \$RunH1('/um', ['X-Request-Id' => 'v-1']),
   \$RunH1('/avisos', ['X-Request-Id' => 'v-2']),
   \$RunH1('/nada', ['X-Request-Id' => 'v-3']),
   \$RunH1('/a', ['X-Request-Id' => 'v-4']),
];

// 3) HTTP/2 unmediated & mediated
HTTP_Server_CLI::\$Router = new Router;
HTTP_Server_CLI::\$Response = new Response;
\$WPI->Router = HTTP_Server_CLI::\$Router;
SAPI::\$Middlewares = new Middlewares;
SAPI::\$Handler = \$Handler;
\$h2Unmed = \$RunH2([['/um'], ['/avisos'], ['/nada'], ['/a']]);

HTTP_Server_CLI::\$Router = new Router;
HTTP_Server_CLI::\$Response = new Response;
\$WPI->Router = HTTP_Server_CLI::\$Router;
SAPI::\$Middlewares = new Middlewares;
SAPI::\$Middlewares->pipe(new RequestId);
SAPI::\$Handler = \$Handler;
\$h2Med = \$RunH2([
   ['/um', [['x-request-id', 'h2v-1']]],
   ['/avisos', [['x-request-id', 'h2v-2']]],
   ['/nada', [['x-request-id', 'h2v-3']]],
   ['/a', [['x-request-id', 'h2v-4']]],
]);

// 4) Encoder_Testing unmediated & mediated
\$PreRenderMw = new class implements Middleware {
   public function process (object \$Request, object \$Response, Closure \$Next): object
   {
      /** @var Response \$Response */
      \$Response->View->render('avisos', ['avisos' => []]);

      return \$Next(\$Request, \$Response);
   }
};
HTTP_Server_CLI::\$Router = new Router;
HTTP_Server_CLI::\$Response = new Response;
\$WPI->Router = HTTP_Server_CLI::\$Router;
SAPI::\$Middlewares = new Middlewares;
SAPI::\$Middlewares->pipe(\$PreRenderMw);
SAPI::\$Handler = \$Handler;
\$h1PreRender = [\$RunH1('/um'), \$RunH1('/nada'), \$RunH1('/a')];

HTTP_Server_CLI::\$Router = new Router;
HTTP_Server_CLI::\$Response = new Response;
\$WPI->Router = HTTP_Server_CLI::\$Router;
SAPI::\$Middlewares = new Middlewares;
SAPI::\$Middlewares->pipe(\$PreRenderMw);
SAPI::\$Handler = \$Handler;
\$h2PreRender = \$RunH2([['/um'], ['/nada'], ['/a']]);

\$NoopReq = static fn (): string => '';
\$NoopTest = static fn (): true => true;
SAPI::\$Tests = [
   HTTP_Server_CLI::class => [
      0 => new HTTPTest(response: \$Handler, test: \$NoopTest, request: \$NoopReq),
      1 => new HTTPTest(response: \$Handler, test: \$NoopTest, request: \$NoopReq, middlewares: [new RequestId]),
      2 => new HTTPTest(response: \$Handler, test: \$NoopTest, request: \$NoopReq, middlewares: [\$PreRenderMw]),
   ],
];
\$RunTesting = static function (string \$URI, int \$idx) use (\$MakeConn): array {
   [\$Conn] = \$MakeConn();
   \$lines = "GET {\$URI} HTTP/1.1\\r\\nHost: localhost\\r\\nX-Bootgly-Test: {\$idx}\\r\\n\\r\\n";
   HTTP_Server_CLI::\$Request = new Request;
   HTTP_Server_CLI::\$Decoder = new Decoder_;
   HTTP_Server_CLI::\$Request->decode(\$Conn, \$lines, strlen(\$lines));
   \$len = null;
   \$raw = Encoder_Testing::encode(\$Conn, \$len);
   \$sep = strpos(\$raw, "\\r\\n\\r\\n");
   \$head = \$sep !== false ? substr(\$raw, 0, \$sep) : \$raw;
   \$body = \$sep !== false ? substr(\$raw, \$sep + 4) : '';
   \$code = preg_match('/\\AHTTP\\/1\\.1 ([0-9]{3})\\b/', \$head, \$m) === 1 ? (int) \$m[1] : 0;

   return [
      'code' => \$code,
      'body' => \$body,
      'xfo' => str_contains(\$head, 'X-Frame-Options: SAMEORIGIN'),
      'rid' => str_contains(\$head, 'X-Request-Id:'),
   ];
};
HTTP_Server_CLI::\$Router = new Router;
HTTP_Server_CLI::\$Response = new Response;
\$WPI->Router = HTTP_Server_CLI::\$Router;
\$etUnmed = [\$RunTesting('/um', 0), \$RunTesting('/avisos', 0), \$RunTesting('/nada', 0), \$RunTesting('/a', 0)];
\$etMed = [\$RunTesting('/um', 1), \$RunTesting('/avisos', 1), \$RunTesting('/nada', 1), \$RunTesting('/a', 1)];
\$etPreRender = [\$RunTesting('/um', 2), \$RunTesting('/nada', 2), \$RunTesting('/a', 2)];

echo json_encode([
   'h1Unmed' => \$h1Unmed,
   'h1Med' => \$h1Med,
   'h2Unmed' => \$h2Unmed,
   'h2Med' => \$h2Med,
   'etUnmed' => \$etUnmed,
   'etMed' => \$etMed,
   'h1PreRender' => \$h1PreRender,
   'h2PreRender' => \$h2PreRender,
   'etPreRender' => \$etPreRender,
]);
PHP);
         $viewOut = [];
         $viewRc = 1;
         exec(escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 ' . escapeshellarg($viewProbeScript) . ' 2>&1', $viewOut, $viewRc);
         $viewJson = json_decode(implode("\n", $viewOut), true);
         $viewCodes = static fn (mixed $rows): array => is_array($rows)
            ? array_map(static fn (mixed $r): int => is_array($r) ? (int) ($r['code'] ?? 0) : 0, $rows)
            : [];

         yield new Assertion(
            description: 'Item 69 (ENC-21): empty View->render() without return responds 200 (empty body) across HTTP/1.1, HTTP/2 and Encoder_Testing (unmediated & RequestId), while subsequent unmatched /nada returns 404 + SecureHeaders',
         )
            ->expect([
               'rc' => $viewRc,
               'h1_unmed_codes' => $viewCodes($viewJson['h1Unmed'] ?? null),
               'h1_unmed_bodies' => [
                  $viewJson['h1Unmed'][0]['body'] ?? null,
                  $viewJson['h1Unmed'][1]['body'] ?? null,
               ],
               'h1_unmed_nada_xfo' => (bool) ($viewJson['h1Unmed'][2]['xfo'] ?? false),
               'h1_med_codes' => $viewCodes($viewJson['h1Med'] ?? null),
               'h1_med_avisos_rid' => (bool) ($viewJson['h1Med'][1]['rid'] ?? false) && ($viewJson['h1Med'][1]['body'] ?? null) === '',
               'h1_med_nada_xfo_rid' => (bool) ($viewJson['h1Med'][2]['xfo'] ?? false) && (bool) ($viewJson['h1Med'][2]['rid'] ?? false),
               'h2_unmed_codes' => $viewCodes($viewJson['h2Unmed'] ?? null),
               'h2_med_codes' => $viewCodes($viewJson['h2Med'] ?? null),
               'et_unmed_codes' => $viewCodes($viewJson['etUnmed'] ?? null),
               'et_unmed_nada_xfo' => (bool) ($viewJson['etUnmed'][2]['xfo'] ?? false),
               'et_med_codes' => $viewCodes($viewJson['etMed'] ?? null),
               'et_med_avisos_rid' => (bool) ($viewJson['etMed'][1]['rid'] ?? false) && ($viewJson['etMed'][1]['body'] ?? null) === '',
               'et_med_nada_xfo_rid' => (bool) ($viewJson['etMed'][2]['xfo'] ?? false) && (bool) ($viewJson['etMed'][2]['rid'] ?? false),
               'h1_prerender_codes' => $viewCodes($viewJson['h1PreRender'] ?? null),
               'h2_prerender_codes' => $viewCodes($viewJson['h2PreRender'] ?? null),
               'et_prerender_codes' => $viewCodes($viewJson['etPreRender'] ?? null),
            ])
            ->to->be([
               'rc' => 0,
               'h1_unmed_codes' => [200, 200, 404, 200],
               'h1_unmed_bodies' => ['oi', ''],
               'h1_unmed_nada_xfo' => true,
               'h1_med_codes' => [200, 200, 404, 200],
               'h1_med_avisos_rid' => true,
               'h1_med_nada_xfo_rid' => true,
               'h2_unmed_codes' => [200, 200, 404, 200],
               'h2_med_codes' => [200, 200, 404, 200],
               'et_unmed_codes' => [200, 200, 404, 200],
               'et_unmed_nada_xfo' => true,
               'et_med_codes' => [200, 200, 404, 200],
               'et_med_avisos_rid' => true,
               'et_med_nada_xfo_rid' => true,
               'h1_prerender_codes' => [200, 404, 200],
               'h2_prerender_codes' => [200, 404, 200],
               'et_prerender_codes' => [200, 404, 200],
            ])
            ->assert();

         // =================================================================
         // # 3. Item 49a — Downloads.php O_CLOEXEC on .lock.downloads
         //      (both fresh create x+be, reopen c+be, worker bind r+be, and pcntl_exec)
         // =================================================================
         $lockDir = "{$tempRoot}/lockdir";
         mkdir($lockDir, 0700, true);
         $lockFile = "{$lockDir}/HTTP_Server_CLI.18267.lock.downloads";

         // 3A. Fresh creation ('x+be') + reserve/peek/release + reopen ('c+be')
         Downloads::destroy();
         $initCreate = Downloads::init(path: $lockFile);
         $reserved = Downloads::reserve(64);
         $peek64 = Downloads::peek();
         Downloads::release(64);
         $peek0 = Downloads::peek();

         $CheckCloexec = static function (string $targetPath): array {
            $found = 0;
            $cloexec = 0;
            if (is_dir('/proc/self/fd') === false) {
               return ['found' => -1, 'cloexec' => -1];
            }
            foreach (glob('/proc/self/fd/*') ?: [] as $entry) {
               if (@readlink($entry) === $targetPath) {
                  $found++;
                  $num = basename($entry);
                  $info = @file_get_contents("/proc/self/fdinfo/{$num}");
                  if (
                     is_string($info)
                     && preg_match('/^flags:\s*([0-7]+)/m', $info, $fm) === 1
                     && (octdec($fm[1]) & 02000000) !== 0
                  ) {
                     $cloexec++;
                  }
               }
            }

            return ['found' => $found, 'cloexec' => $cloexec];
         };
         $fdAfterCreate = $CheckCloexec($lockFile);

         // Reopen existing inode ('c+be')
         Downloads::destroy();
         $initReopen = Downloads::init(path: $lockFile);
         $fdAfterReopen = $CheckCloexec($lockFile);

         // 3B. Subprocess proof: worker bind ('r+be') has O_CLOEXEC AND pcntl_exec inherits 0 .lock.downloads FDs
         $execProof = 'skipped';
         if (function_exists('pcntl_fork') && function_exists('pcntl_exec') && is_dir('/proc/self/fd')) {
            $outFile = "{$tempRoot}/cloexec.out";
            $probeCode = '
               $target = $argv[1];
               $out = $argv[2];
               $inherited = 0;
               foreach (glob("/proc/self/fd/*") ?: [] as $fd) {
                  if (@readlink($fd) === $target) {
                     $inherited++;
                  }
               }
               file_put_contents($out, "inherited={$inherited}");
            ';
            $pid = pcntl_fork();
            if ($pid === 0) {
               // Child simulates worker bind() ('r+be') then reload pcntl_exec()
               $boundOk = Downloads::reserve(16);
               $workerFd = $CheckCloexec($lockFile);
               Downloads::release(16);
               if ($boundOk === false || $workerFd['found'] !== 1 || $workerFd['cloexec'] !== 1) {
                  $encodedFd = json_encode($workerFd);
                  file_put_contents($outFile, "worker_fd_fail={$encodedFd}");
                  exit(1);
               }
               pcntl_exec(PHP_BINARY, ['-r', $probeCode, $lockFile, $outFile]);
               exit(2);
            }
            if ($pid > 0) {
               $status = 0;
               pcntl_waitpid($pid, $status);
               $execProof = is_file($outFile) ? trim((string) file_get_contents($outFile)) : 'no-output';
            }
         }
         Downloads::destroy();

         yield new Assertion(
            description: 'Downloads::open() sets O_CLOEXEC on create (x+be), reopen (c+be), and worker bind (r+be), leaking zero .lock.downloads FDs across pcntl_exec',
         )
            ->expect([
               'init_create' => $initCreate,
               'reserve_peek_release' => $reserved && $peek64 === 64 && $peek0 === 0,
               'fd_create_cloexec' => is_dir('/proc/self/fd') ? ($fdAfterCreate === ['found' => 1, 'cloexec' => 1]) : true,
               'init_reopen' => $initReopen,
               'fd_reopen_cloexec' => is_dir('/proc/self/fd') ? ($fdAfterReopen === ['found' => 1, 'cloexec' => 1]) : true,
               'pcntl_exec_inherited' => (function_exists('pcntl_fork') && function_exists('pcntl_exec') && is_dir('/proc/self/fd'))
                  ? ($execProof === 'inherited=0')
                  : true,
            ])
            ->to->be([
               'init_create' => true,
               'reserve_peek_release' => true,
               'fd_create_cloexec' => true,
               'init_reopen' => true,
               'fd_reopen_cloexec' => true,
               'pcntl_exec_inherited' => true,
            ])
            ->assert();
      }
      finally {
         foreach ($Live as $Conn) {
            try {
               $Conn->close();
            }
            catch (Throwable) {
            }
         }
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               @fclose($Socket);
            }
         }
         $RestoreDownloads($savedDownloads);
         Cache::flush();
         Timer::del();
         Display::show($savedDisplay);
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $savedDecoders;
         TCP_Server_CLI::$ListenerProtocols = $savedListenerProtocols;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         if ($OldRequest !== null) {
            HTTP_Server_CLI::$Request = $OldRequest;
         }
         if ($OldResponse !== null) {
            HTTP_Server_CLI::$Response = $OldResponse;
         }
         if ($OldRouter !== null) {
            HTTP_Server_CLI::$Router = $OldRouter;
         }
         HTTP_Server_CLI::$health = $oldHealth;
         HTTP_Server_CLI::$healths = $oldHealths;
         HTTP_Server_CLI::$metrics = $oldMetrics;
         if ($OldWPIServer !== null) {
            $WPI->Server = $OldWPIServer;
         }
         if ($OldWPIRequest !== null) {
            $WPI->Request = $OldWPIRequest;
         }
         if ($OldWPIResponse !== null) {
            $WPI->Response = $OldWPIResponse;
         }
         if ($OldWPIRouter !== null) {
            $WPI->Router = $OldWPIRouter;
         }
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($OldMiddlewares !== null) {
            SAPI::$Middlewares = $OldMiddlewares;
         }
         if ($oldTests !== null) {
            SAPI::$Tests = $oldTests;
         }
         SAPI::$Environment = $OldEnvironment;
         Catcher::$Environment = $OldCatcher;
         Emitter::$Instance = $OldEmitter;
         Request::$allowedHosts = $oldAllowedHosts;
         Request::$maxBodySize = $oldMaxBodySize;
         Request::$maxFileSize = $oldMaxFileSize;
         Request::$maxStreamBodySize = $oldMaxStreamBodySize;
         Decoder_HTTP2::$Streamed = $OldStreamed;
         if ($tempRoot !== null) {
            remove_recursively($tempRoot);
         }
      }
   })
);
