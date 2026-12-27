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
use Bootgly\ABI\Events\Emitter;
use Bootgly\ABI\Resources\Storage\Drivers\Local;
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
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame as H2Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs\Listener;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Chunked;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Waiting;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Configs as RequestConfigs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Frame;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RequestId;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\SecureHeaders;


return new Test(
   description: 'HTTP Server RC1 defects: UTF-8 upload filenames, configurable maxBodyTime, multipart boundary parsing, unmatched 404 + intercept(), scoped health, and Request listener/serverPort',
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
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $oldProtocols = HTTP_Server_CLI::$protocols;
      $oldModes = HTTP_Server_CLI::$modes;
      $oldEnableH2 = HTTP_Server_CLI::$enableHTTP2;
      $oldHealth = HTTP_Server_CLI::$health;
      $oldHealths = HTTP_Server_CLI::$healths;
      $oldPorts = HTTP_Server_CLI::$ports;
      $oldMetrics = HTTP_Server_CLI::$metrics;
      $OldAccess = HTTP_Server_CLI::$Access;
      $OldCensus = HTTP_Server_CLI::$Census;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldEnvironment = SAPI::$Environment;
      $OldCatcher = Catcher::$Environment;
      $OldEmitter = Emitter::$Instance;
      $oldMaxBodyTime = Request::$maxBodyTime;
      $oldH2WallTime = Decoder_HTTP2::$maxRequestWallTime;
      $oldAllowedHosts = Request::$allowedHosts;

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

         $tempRoot = Temporaries::reserve('rc1-http-server');
         $downloadsReady = Downloads::init(path: "{$tempRoot}/downloads.counter");
         if ($downloadsReady === false) {
            throw new RuntimeException('Downloads::init failed');
         }

         TCP_Server_CLI::$context = [];
         $Server = new HTTP_Server_CLI(Modes::Test);
         $Server->configure(new Configs(host: '127.0.0.1', port: 18260, workers: 1));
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
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Environment = Environments::Test;
         Catcher::$Environment = null;
         Request::$allowedHosts = [];
         Emitter::$Instance = new Emitter;

         $ListenerProp = new ReflectionProperty(Connection::class, 'listener');
         $MakeConn = static function (int $listener = 0, bool $encrypted = false) use (&$Sockets, &$Live, $ListenerProp): array {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('stream_socket_pair failed');
            }
            stream_set_blocking($Pair[0], false);
            stream_set_blocking($Pair[1], false);
            $Sockets[] = $Pair[0];
            $Sockets[] = $Pair[1];
            $Conn = new Connection($Pair[0], '127.0.0.1', 55000 + count($Live));
            $Conn->encrypted = $encrypted;
            $ListenerProp->setValue($Conn, $listener);
            $Live[] = $Conn;

            return [$Conn, $Pair[0], $Pair[1]];
         };

         // =================================================================
         // # 1. Item 31 (REQ-9 / C-REQ-8): Frame::delimit() RFC compliance
         // =================================================================
         $accepted = [
            'plain' => Frame::delimit('multipart/form-data; boundary=XbO'),
            'trailing_param' => Frame::delimit('multipart/form-data; boundary=XbO; charset=utf-8'),
            'quoted_trailing' => Frame::delimit('multipart/form-data; boundary="XbO"; charset=utf-8'),
            'mixed_case' => Frame::delimit('multipart/form-data; Boundary=XbO'),
            'upper_quoted' => Frame::delimit('multipart/form-data; BOUNDARY="XbO"; foo=bar'),
            'preceding_param' => Frame::delimit('multipart/form-data; charset=utf-8; boundary=XbO'),
            'quoted_decoy' => Frame::delimit('multipart/form-data; foo="; boundary=evil"; boundary=XbO'),
            'escaped_decoy' => Frame::delimit('multipart/form-data; foo="a\"; boundary=evil"; boundary=XbO'),
            'bchars_specials' => Frame::delimit("multipart/form-data; boundary=a/b:c=d+e'f(g),h-i.j?k"),
            'quoted_inner_space' => Frame::delimit('multipart/form-data; boundary="gc0pJq0M 08jU534c0p"'),
            'ws_before_semi_unquoted' => Frame::delimit('multipart/form-data; boundary=XbO ; charset=utf-8'),
            'ws_before_semi_quoted' => Frame::delimit('multipart/form-data; boundary="XbO" ; charset=utf-8'),
            'trailing_semi' => Frame::delimit('multipart/form-data; boundary=XbO;'),
            'bare_fragment' => Frame::delimit('boundary=XbO'),
         ];
         yield new Assertion(
            description: 'Frame::delimit() accepts case-variant boundary, quoted/unquoted values, inner spaces when quoted, trailing/preceding params, and ignores decoy quoted params',
         )
            ->expect($accepted)
            ->to->be([
               'plain' => '--XbO',
               'trailing_param' => '--XbO',
               'quoted_trailing' => '--XbO',
               'mixed_case' => '--XbO',
               'upper_quoted' => '--XbO',
               'preceding_param' => '--XbO',
               'quoted_decoy' => '--XbO',
               'escaped_decoy' => '--XbO',
               'bchars_specials' => "--a/b:c=d+e'f(g),h-i.j?k",
               'quoted_inner_space' => '--gc0pJq0M 08jU534c0p',
               'ws_before_semi_unquoted' => '--XbO',
               'ws_before_semi_quoted' => '--XbO',
               'trailing_semi' => '--XbO',
               'bare_fragment' => '--XbO',
            ])
            ->assert();

         $rejected = [
            'prefix_name' => Frame::delimit('multipart/form-data; xboundary=XbO'),
            'suffix_name' => Frame::delimit('multipart/form-data; boundaryx=XbO'),
            'unclosed_quote' => Frame::delimit('multipart/form-data; boundary="XbO'),
            'stray_quote' => Frame::delimit('multipart/form-data; boundary=XbO"'),
            'quoted_trailing_space' => Frame::delimit('multipart/form-data; boundary="XbO "'),
            'trailing_garbage' => Frame::delimit('multipart/form-data; boundary="XbO"junk'),
            'duplicate_same' => Frame::delimit('multipart/form-data; boundary=XbO; boundary=XbO'),
            'duplicate_diff' => Frame::delimit('multipart/form-data; boundary=a; boundary=b'),
            'duplicate_quoted' => Frame::delimit('multipart/form-data; boundary="a"; boundary="b"'),
            'backslash_quoted' => Frame::delimit('multipart/form-data; boundary="a\\b"'),
            'empty_unquoted' => Frame::delimit('multipart/form-data; boundary='),
            'empty_quoted' => Frame::delimit('multipart/form-data; boundary=""'),
            'over_70' => Frame::delimit('multipart/form-data; boundary=' . str_repeat('a', 71)),
            'only_decoy' => Frame::delimit('multipart/form-data; foo="; boundary=evil"'),
            'missing_eq' => Frame::delimit('multipart/form-data; boundary=XbO; broken'),
         ];
         yield new Assertion(
            description: 'Frame::delimit() rejects prefix/suffix names, unmatched quotes, trailing space, duplicate boundaries, backslash escapes, oversize/empty values, and decoy-only headers',
         )
            ->expect($rejected)
            ->to->be([
               'prefix_name' => '',
               'suffix_name' => '',
               'unclosed_quote' => '',
               'stray_quote' => '',
               'quoted_trailing_space' => '',
               'trailing_garbage' => '',
               'duplicate_same' => '',
               'duplicate_diff' => '',
               'duplicate_quoted' => '',
               'backslash_quoted' => '',
               'empty_unquoted' => '',
               'empty_quoted' => '',
               'over_70' => '',
               'only_decoy' => '',
               'missing_eq' => '',
            ])
            ->assert();

         // ReDoS bound: 4 KiB adversarial header scans linearly in < 50 ms
         $t0 = hrtime(true);
         $redos = Frame::delimit('multipart/form-data; ' . str_repeat('a=";"; ', 512) . 'boundary="XbO');
         $elapsedMs = (hrtime(true) - $t0) / 1_000_000;
         yield new Assertion(
            description: 'Frame::delimit() scans 4 KiB adversarial header linearly without backtracking',
         )
            ->expect($redos === '' && $elapsedMs < 50.0)
            ->to->be(true)
            ->assert();

         // =================================================================
         // # 2. Item 27 (DEC-19): UTF-8 upload filename sanitization & store()
         // =================================================================
         $Upload = static function (string $filename) use ($MakeConn): Request {
            $boundary = 'UTF8BOUNDARY';
            $body = "--{$boundary}\r\n"
               . "Content-Disposition: form-data; name=\"file\"; filename=\"{$filename}\"\r\n"
               . "Content-Type: application/pdf\r\n\r\n"
               . "pdf-bytes\r\n"
               . "--{$boundary}--\r\n";
            $raw = "POST /upload HTTP/1.1\r\nHost: localhost\r\n"
               . "Content-Type: multipart/form-data; boundary={$boundary}\r\n"
               . 'Content-Length: ' . strlen($body) . "\r\n\r\n"
               . $body;
            [$Conn] = $MakeConn();
            $Req = new Request;
            $State = $Req->decode($Conn, $raw, strlen($raw));
            if ($State !== States::Complete) {
               throw new RuntimeException("Upload decode failed for filename");
            }

            return $Req;
         };

         $nfd = "Orc\xCC\xA7amento Joa\xCC\x83o.pdf";
         $ReqNfc = $Upload('Orçamento João.pdf');
         $ReqNfd = $Upload($nfd);
         $ReqLead = $Upload('Água🔥.pdf');
         $ReqTrav = $Upload('../../etc/x<y>.pdf');
         $ReqDot = $Upload('.htaccess');
         $ReqDots = $Upload('...');
         $ReqBidi = $Upload("bad\xE2\x80\xAEname.pdf");
         $ReqBadUtf8 = $Upload("Or\xE7amento.pdf");

         $Disk = new Local("{$tempRoot}/disk");
         $storedPath = $ReqNfc->store('file', '', $Disk);
         $storedExists = is_string($storedPath) && $Disk->check($storedPath);

         yield new Assertion(
            description: 'Decoder_Downloading preserves NFC/NFD UTF-8 letters while stripping traversal, hidden dots, BiDi/emoji, and falling back on invalid UTF-8',
         )
            ->expect([
               'nfc' => $ReqNfc->files['file']['name'],
               'nfd' => $ReqNfd->files['file']['name'],
               'lead_emoji' => $ReqLead->files['file']['name'],
               'traversal' => $ReqTrav->files['file']['name'],
               'hidden_dot' => $ReqDot->files['file']['name'],
               'only_dots' => $ReqDots->files['file']['name'],
               'bidi' => $ReqBidi->files['file']['name'],
               'invalid_utf8' => $ReqBadUtf8->files['file']['name'],
               'stored_path' => $storedPath,
               'stored_exists' => $storedExists,
            ])
            ->to->be([
               'nfc' => 'Orçamento João.pdf',
               'nfd' => $nfd,
               'lead_emoji' => 'Água_.pdf',
               'traversal' => 'x_y_.pdf',
               'hidden_dot' => 'htaccess',
               'only_dots' => 'upload',
               'bidi' => 'bad_name.pdf',
               'invalid_utf8' => 'Or_amento.pdf',
               'stored_path' => 'Orçamento João.pdf',
               'stored_exists' => true,
            ])
            ->assert();

         foreach ([$ReqNfc, $ReqNfd, $ReqLead, $ReqTrav, $ReqDot, $ReqDots, $ReqBidi, $ReqBadUtf8] as $R) {
            $R->clean();
         }

         // =================================================================
         // # 3. Item 28: Request\Configs(maxBodyTime:) across all 4 decoders
         // =================================================================
         $invalidBodyTimes = [];
         foreach ([0, -1, -60] as $bad) {
            try {
               new RequestConfigs(maxBodyTime: $bad);
               $invalidBodyTimes[$bad] = 'accepted';
            }
            catch (InvalidArgumentException) {
               $invalidBodyTimes[$bad] = 'rejected';
            }
         }
         yield new Assertion(
            description: 'Request\Configs rejects maxBodyTime < 1 (never allows unbounded Slowloris)',
         )
            ->expect($invalidBodyTimes)
            ->to->be([0 => 'rejected', -1 => 'rejected', -60 => 'rejected'])
            ->assert();

         $Server->configure(new RequestConfigs(maxBodyTime: 420));
         yield new Assertion(
            description: 'HTTP_Server_CLI::configure() applies maxBodyTime to Request::$maxBodyTime and Decoder_HTTP2::$maxRequestWallTime',
         )
            ->expect([Request::$maxBodyTime, Decoder_HTTP2::$maxRequestWallTime])
            ->to->be([420, 420])
            ->assert();

         // Null maxBodyTime leaves configured values untouched
         $Server->configure(new RequestConfigs(maxBodySize: Request::$maxBodySize));
         yield new Assertion(
            description: 'Omitting maxBodyTime preserves existing configured deadline',
         )
            ->expect([Request::$maxBodyTime, Decoder_HTTP2::$maxRequestWallTime])
            ->to->be([420, 420])
            ->assert();

         $WaitDecProp = new ReflectionProperty(Decoder_Waiting::class, 'decoded');
         $DownDecProp = new ReflectionProperty(Decoder_Downloading::class, 'decoded');
         $ChunkDecProp = new ReflectionProperty(Decoder_Chunked::class, 'decoded');
         $ChunkTrProp = new ReflectionProperty(Decoder_Chunked::class, 'trailerStarted');

         $W = new Decoder_Waiting;
         $W->init();
         $D = new Decoder_Downloading;
         $D->init('--B');
         $C = new Decoder_Chunked;
         $C->init();

         // At 420 s: 120 s elapsed is NOT expired; 421 s elapsed IS expired (and chunked trailer stays 5 s)
         $now = time();
         $WaitDecProp->setValue($W, $now - 120);
         $DownDecProp->setValue($D, $now - 120);
         $ChunkDecProp->setValue($C, $now - 120);
         $notExpiredAt120 = [$W->expire(), $D->expire(), $C->expire()];

         $WaitDecProp->setValue($W, $now - 421);
         $DownDecProp->setValue($D, $now - 421);
         $ChunkDecProp->setValue($C, $now - 421);
         $expiredAt421 = [$W->expire(), $D->expire(), $C->expire()];

         // Trailer deadline stays 5 s even with maxBodyTime = 420
         $ChunkDecProp->setValue($C, $now - 10);
         $ChunkTrProp->setValue($C, $now - 6);
         $trailerExpiredAt6 = $C->expire();

         // Tightened maxBodyTime = 5 expires at 6 s across all 3 HTTP/1.1 decoders
         Request::$maxBodyTime = 5;
         $ChunkTrProp->setValue($C, 0);
         $WaitDecProp->setValue($W, $now - 6);
         $DownDecProp->setValue($D, $now - 6);
         $ChunkDecProp->setValue($C, $now - 6);
         $expiredAt6 = [$W->expire(), $D->expire(), $C->expire()];

         // Direct invalid static write (0) clamps to 1 s (not 0 s!) across all 4 decoders
         Request::$maxBodyTime = 0;
         $nowClamp = time();
         $WaitDecProp->setValue($W, $nowClamp);
         $DownDecProp->setValue($D, $nowClamp);
         $ChunkDecProp->setValue($C, $nowClamp);
         $clampedNotImmediate = [$W->expire(), $D->expire(), $C->expire()];
         $WaitDecProp->setValue($W, $nowClamp - 2);
         $DownDecProp->setValue($D, $nowClamp - 2);
         $ChunkDecProp->setValue($C, $nowClamp - 2);
         $clampedFailClosed = [$W->expire(), $D->expire(), $C->expire()];

         // HTTP/2 stream deadline honors Request::$maxBodyTime directly (multipart + raw JSON) and clamps 0 to 1 s
         $H2Deadline = static function (null|int $seconds, bool $multipart = true, bool $setWallTime = false) use ($MakeConn): float {
            Request::$maxBodyTime = $seconds;
            Decoder_HTTP2::$maxRequestWallTime = $setWallTime && $seconds !== null ? $seconds : 300;
            [$Conn] = $MakeConn(encrypted: true);
            $H2 = new Decoder_HTTP2;
            $Conn->Decoder = $H2;
            $headers = H2Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS,
               1,
               HPACK::encode([
                  [':method', 'POST'],
                  [':scheme', 'https'],
                  [':path', '/upload'],
                  [':authority', 'localhost'],
                  ['content-type', $multipart ? 'multipart/form-data; boundary=H2B' : 'application/json'],
                  ['content-length', '1000000'],
               ])
            );
            $wire = HTTP2::PREFACE . H2Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $headers;
            $tBefore = (int) hrtime(true);
            $H2->decode($Conn, $wire, strlen($wire));
            $Stream = $H2->Streams[1] ?? null;
            $delta = $Stream !== null ? ($Stream->deadline - $tBefore) / 1_000_000_000 : -1.0;
            $H2->disconnect();

            return $delta;
         };
         $h2Delta420 = $H2Deadline(420, true, false);
         $h2Delta15 = $H2Deadline(15, true, false);
         $h2RawDirect5 = $H2Deadline(5, false, false);
         $h2Clamp0 = $H2Deadline(0, true, false);

         // Restore null defaults and verify built-in 60/60/30 defaults remain intact
         Request::$maxBodyTime = null;
         Decoder_HTTP2::$maxRequestWallTime = 300;
         $now = time();
         $WaitDecProp->setValue($W, $now - 61);
         $DownDecProp->setValue($D, $now - 61);
         $ChunkDecProp->setValue($C, $now - 31);
         $defaultsRestored = [$W->expire(), $D->expire(), $C->expire()];

         yield new Assertion(
            description: 'All 4 body decoders honor Request::$maxBodyTime (widened >300s, tightened, direct HTTP/2 raw+multipart, fail-closed 1s clamp, trailer=5s, and default restoration)',
         )
            ->expect([
               'not_expired_120' => $notExpiredAt120,
               'expired_421' => $expiredAt421,
               'trailer_expired_6' => $trailerExpiredAt6,
               'expired_tight_6' => $expiredAt6,
               'clamped_not_immediate' => $clampedNotImmediate,
               'clamped_fail_closed' => $clampedFailClosed,
               'h2_420_in_range' => $h2Delta420 > 400.0 && $h2Delta420 < 430.0,
               'h2_15_in_range' => $h2Delta15 > 10.0 && $h2Delta15 < 20.0,
               'h2_raw_direct_5_in_range' => $h2RawDirect5 > 2.0 && $h2RawDirect5 < 8.0,
               'h2_clamp_1s' => $h2Clamp0 > 0.5 && $h2Clamp0 < 2.5,
               'defaults_restored' => $defaultsRestored,
            ])
            ->to->be([
               'not_expired_120' => [false, false, false],
               'expired_421' => [true, true, true],
               'trailer_expired_6' => true,
               'expired_tight_6' => [true, true, true],
               'clamped_not_immediate' => [false, false, false],
               'clamped_fail_closed' => [true, true, true],
               'h2_420_in_range' => true,
               'h2_15_in_range' => true,
               'h2_raw_direct_5_in_range' => true,
               'h2_clamp_1s' => true,
               'defaults_restored' => [true, true, true],
            ])
            ->assert();

         // =================================================================
         // # 4. Item 17 (RTR-31): Unmatched route 404 + intercept() middlewares
         // =================================================================
         $RunWire = static function (string $raw, int $listener = 0) use ($MakeConn): string {
            [$Conn] = $MakeConn($listener);
            HTTP_Server_CLI::$Request = new Request;
            HTTP_Server_CLI::$Response = new Response;
            HTTP_Server_CLI::$Decoder = new Decoder_;
            $State = HTTP_Server_CLI::$Request->decode($Conn, $raw, strlen($raw));
            if ($State !== States::Complete) {
               throw new RuntimeException('Request::decode failed');
            }
            $len = null;

            return Encoder_::encode($Conn, $len);
         };

         // 4A. Generator handler + intercept(SecureHeaders): cold & warm miss -> 404 + X-Frame-Options
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Rt): Generator {
            $Rt->intercept(new SecureHeaders);
            yield $Rt->route('/a', static fn (Request $R, Response $P): Response => $P->send('ok'), 'GET');
         };
         $wColdMiss = $RunWire("GET /nada HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $wWarmHit = $RunWire("GET /a HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $wWarmMiss = $RunWire("GET /nada HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $wWrongMethod = $RunWire("POST /a HTTP/1.1\r\nHost: localhost\r\n\r\n");

         // 4B. Direct-call handler (no yield) with both intercept() AND response mutation without return
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Rt): void {
            $Rt->intercept(new SecureHeaders);
            $Rt->route('/a', static fn (Request $R, Response $P): Response => $P->send('a'), 'GET');
            if ($Req->URI === '/mutated') {
               $Res->send('mutated');
            }
            else if ($Req->URI === '/header-only') {
               $Res->Header->set('X-Mutated', 'yes');
            }
         };
         $wDirectMiss = $RunWire("GET /nada HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $wMutatedBody = $RunWire("GET /mutated HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $wMutatedHeader = $RunWire("GET /header-only HTTP/1.1\r\nHost: localhost\r\n\r\n");

         // 4C. Global pre-middleware (RequestId) + Router intercept(SecureHeaders) STILL returns 404!
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Middlewares->prepend(new RequestId);
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Rt): Generator {
            $Rt->intercept(new SecureHeaders);
            yield $Rt->route('/a', static fn (Request $R, Response $P): Response => $P->send('a'), 'GET');
         };
         $wMediatedMiss = $RunWire("GET /nada HTTP/1.1\r\nHost: localhost\r\nX-Request-Id: req-404\r\n\r\n");

         // 4D. Bare handler (0 routes) returning void stays 200 (never turned into 404)
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = static function (Request $Req, Response $Res): void {};
         $wBareEmpty = $RunWire("GET /anything HTTP/1.1\r\nHost: localhost\r\n\r\n");

         // 4E. Void handler calling send()/send('')/end() stays 200 (both unmediated & mediated!)
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Rt): void {
            $Rt->intercept(new SecureHeaders);
            $Rt->route('/a', static fn (Request $R, Response $P): Response => $P->send('a'), 'GET');
            if ($Req->URI === '/send-empty') {
               $Res->send('');
            }
            else if ($Req->URI === '/end-empty') {
               $Res->end();
            }
            else if ($Req->URI === '/queued') {
               $Res->Header->queue('Set-Cookie', 'a=1');
            }
            else if ($Req->URI === '/prepared') {
               $Res->Header->prepare(['X-Prep' => '1']);
            }
            else if ($Req->URI === '/type') {
               $Res->Header->type = 'text/plain';
            }
            else if ($Req->URI === '/guard') {
               $Res->guard();
            }
         };
         $wSendEmptyUnmed = $RunWire("GET /send-empty HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $wEndEmptyUnmed = $RunWire("GET /end-empty HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $wQueuedUnmed = $RunWire("GET /queued HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $wPreparedUnmed = $RunWire("GET /prepared HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $wTypeUnmed = $RunWire("GET /type HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $wGuardUnmed = $RunWire("GET /guard HTTP/1.1\r\nHost: localhost\r\n\r\n");

         // 4F. Mediated: void send('') stays 200, mediated mutation stays 200, pre-middleware 503/body NOT clobbered
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Middlewares->prepend(new RequestId);
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Rt): void {
            $Rt->intercept(new SecureHeaders);
            $Rt->route('/a', static fn (Request $R, Response $P): Response => $P->send('a'), 'GET');
            if ($Req->URI === '/med-send') {
               $Res->send('');
            }
            else if ($Req->URI === '/med-header') {
               $Res->Header->set('X-From-Handler', '1');
            }
         };
         $wMedSendEmpty = $RunWire("GET /med-send HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $wMedMutatedHeader = $RunWire("GET /med-header HTTP/1.1\r\nHost: localhost\r\n\r\n");

         $PreStatusMw = new class implements Middleware {
            public function process (object $Request, object $Response, Closure $Next): object
            {
               /** @var Request $Request */
               /** @var Response $Response */
               if ($Request->URI === '/pre-503') {
                  $Response->code(503);
               }
               else if ($Request->URI === '/pre-body') {
                  $Response->Body->raw = 'fallback';
               }

               return $Next($Request, $Response);
            }
         };
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Middlewares->prepend($PreStatusMw);
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Rt): Generator {
            $Rt->intercept(new SecureHeaders);
            yield $Rt->route('/a', static fn (Request $R, Response $P): Response => $P->send('a'), 'GET');
         };
         $wPre503 = $RunWire("GET /pre-503 HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $wPreBody = $RunWire("GET /pre-body HTTP/1.1\r\nHost: localhost\r\n\r\n");

         // 4G. Nested routing() delegation keeps root intercept() middlewares on 404 (both cold & speculative warm)
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Rt): Generator {
            $set = (static function () use ($Rt): Generator {
               $Rt->intercept(new SecureHeaders);
               yield $Rt->route('/a', static fn (Request $R, Response $P): Response => $P->send('a'), 'GET');
            })();
            yield from $Rt->routing($set);
         };
         $wNestedYieldMiss = $RunWire("GET /nada HTTP/1.1\r\nHost: localhost\r\n\r\n");

         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Rt): Generator {
            $Rt->intercept(new SecureHeaders);
            $Rt->route('/a', static fn (Request $R, Response $P): Response => $P->send('a'), 'GET');

            return $Rt->routing();
         };
         $wReturnRoutingMiss = $RunWire("GET /nada HTTP/1.1\r\nHost: localhost\r\n\r\n");

         // 4H. Cold matched empty 200 route, paused Router, and miss() complete() replacement Response
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Rt): Generator {
            $Rt->intercept(new SecureHeaders);
            yield $Rt->route('/empty', static fn (Request $R, Response $P): Response => $P, 'GET');
         };
         $wColdEmptyHit = $RunWire("GET /empty HTTP/1.1\r\nHost: localhost\r\n\r\n");
         HTTP_Server_CLI::$Router->pause();
         $wPausedMiss = $RunWire("GET /nada HTTP/1.1\r\nHost: localhost\r\n\r\n");

         $ReplaceMw = new class implements Middleware {
            public function process (object $Request, object $Response, Closure $Next): object
            {
               /** @var Response $Out */
               $Out = $Next($Request, $Response);
               $Fresh = new Response;

               return $Fresh(code: $Out->code, body: 'custom-miss');
            }
         };
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Rt) use ($ReplaceMw): Generator {
            $Rt->intercept($ReplaceMw);
            yield $Rt->route('/a', static fn (Request $R, Response $P): Response => $P->send('a'), 'GET');
         };
         $wReplacedMiss = $RunWire("GET /nada HTTP/1.1\r\nHost: localhost\r\n\r\n");

         // 4I. Encoder_Testing parity: mediated 404 + send('') 200 + scoped health
         $RunTesting = static function (string $raw, int $listener = 0) use ($MakeConn): string {
            [$Conn] = $MakeConn($listener);
            HTTP_Server_CLI::$Request = new Request;
            HTTP_Server_CLI::$Response = new Response;
            HTTP_Server_CLI::$Decoder = new Decoder_;
            HTTP_Server_CLI::$Request->decode($Conn, $raw, strlen($raw));
            $len = null;

            return Encoder_Testing::encode($Conn, $len);
         };
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Middlewares->prepend(new RequestId);
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Rt): void {
            $Rt->intercept(new SecureHeaders);
            $Rt->route('/a', static fn (Request $R, Response $P): Response => $P->send('a'), 'GET');
            if ($Req->URI === '/send-empty') {
               $Res->send('');
            }
         };
         $wTestMedMiss = $RunTesting("GET /nada HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $wTestSendEmpty = $RunTesting("GET /send-empty HTTP/1.1\r\nHost: localhost\r\n\r\n");

         // 4J. Group-scoped intercept(G) must NEVER leak into root 404 miss (only root O runs),
         //     and cold Router rewind must rebase RootMiddlewares between attempts.
         $MakeHeaderMw = static fn (string $name, string $val): Middleware => new class($name, $val) implements Middleware {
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
         $RootMwO = $MakeHeaderMw('X-Root-O', '1');
         $GroupMwG = $MakeHeaderMw('X-Group-G', '1');
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Rt) use ($RootMwO, $GroupMwG): Generator {
            $Rt->intercept($RootMwO);
            yield $Rt->route('/grp/:*', static function () use ($Rt, $GroupMwG): Generator {
               $Rt->intercept($GroupMwG);
               yield $Rt->route('hit', static fn (Request $R, Response $P): Response => $P->send('grp'), 'GET');
            });
         };
         $wGrpHit = $RunWire("GET /grp/hit HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $wGrpMiss = $RunWire("GET /nada HTTP/1.1\r\nHost: localhost\r\n\r\n");

         // Cold rewind attempt 1 intercepts M1 and answers directly; attempt 2 intercepts M2 and routes -> miss carries M2 only
         $Mw1 = $MakeHeaderMw('X-Attempt-1', '1');
         $Mw2 = $MakeHeaderMw('X-Attempt-2', '1');
         $attempt = 0;
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Rt) use (&$attempt, $Mw1, $Mw2): mixed {
            $attempt++;
            if ($attempt === 1) {
               $Rt->intercept($Mw1);

               return $Res->send('early');
            }
            $Rt->intercept($Mw2);
            $Rt->route('/ok', static fn (Request $R, Response $P): Response => $P->send('ok'), 'GET');

            return null;
         };
         $wAttempt1 = $RunWire("GET /early HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $wAttempt2Miss = $RunWire("GET /nada HTTP/1.1\r\nHost: localhost\r\n\r\n");

         yield new Assertion(
            description: 'Unmatched routed requests return 404 through intercept() middlewares (cold, warm, direct, mediated, nested routing(), Encoder_Testing) while isolating group middlewares and rebasing cold rewind attempts',
         )
            ->expect([
               'cold_miss_404' => str_starts_with($wColdMiss, "HTTP/1.1 404 Not Found\r\n") && str_contains($wColdMiss, 'X-Frame-Options: SAMEORIGIN'),
               'warm_hit_200' => str_starts_with($wWarmHit, "HTTP/1.1 200 OK\r\n") && str_contains($wWarmHit, 'X-Frame-Options: SAMEORIGIN'),
               'warm_miss_404' => str_starts_with($wWarmMiss, "HTTP/1.1 404 Not Found\r\n") && str_contains($wWarmMiss, 'X-Frame-Options: SAMEORIGIN'),
               'wrong_method_404' => str_starts_with($wWrongMethod, "HTTP/1.1 404 Not Found\r\n") && str_contains($wWrongMethod, 'X-Frame-Options: SAMEORIGIN'),
               'direct_miss_404' => str_starts_with($wDirectMiss, "HTTP/1.1 404 Not Found\r\n") && str_contains($wDirectMiss, 'X-Frame-Options: SAMEORIGIN'),
               'mutated_body_200' => str_starts_with($wMutatedBody, "HTTP/1.1 200 OK\r\n") && str_ends_with($wMutatedBody, "\r\n\r\nmutated"),
               'mutated_header_200' => str_starts_with($wMutatedHeader, "HTTP/1.1 200 OK\r\n") && str_contains($wMutatedHeader, 'X-Mutated: yes'),
               'mediated_miss_404' => str_starts_with($wMediatedMiss, "HTTP/1.1 404 Not Found\r\n") && str_contains($wMediatedMiss, 'X-Request-Id: req-404') && str_contains($wMediatedMiss, 'X-Frame-Options: SAMEORIGIN'),
               'bare_empty_200' => str_starts_with($wBareEmpty, "HTTP/1.1 200 OK\r\n"),
               'send_empty_unmed_200' => str_starts_with($wSendEmptyUnmed, "HTTP/1.1 200 OK\r\n"),
               'end_empty_unmed_200' => str_starts_with($wEndEmptyUnmed, "HTTP/1.1 200 OK\r\n"),
               'queued_unmed_200' => str_starts_with($wQueuedUnmed, "HTTP/1.1 200 OK\r\n"),
               'prepared_unmed_200' => str_starts_with($wPreparedUnmed, "HTTP/1.1 200 OK\r\n"),
               'type_unmed_200' => str_starts_with($wTypeUnmed, "HTTP/1.1 200 OK\r\n"),
               'guard_unmed_200' => str_starts_with($wGuardUnmed, "HTTP/1.1 200 OK\r\n"),
               'med_send_empty_200' => str_starts_with($wMedSendEmpty, "HTTP/1.1 200 OK\r\n"),
               'med_mutated_header_200' => str_starts_with($wMedMutatedHeader, "HTTP/1.1 200 OK\r\n") && str_contains($wMedMutatedHeader, 'X-From-Handler: 1'),
               'pre_503_preserved' => str_starts_with($wPre503, "HTTP/1.1 503 Service Unavailable\r\n"),
               'pre_body_preserved' => str_starts_with($wPreBody, "HTTP/1.1 200 OK\r\n") && str_ends_with($wPreBody, "\r\n\r\nfallback"),
               'nested_yield_miss_xfo' => str_starts_with($wNestedYieldMiss, "HTTP/1.1 404 Not Found\r\n") && str_contains($wNestedYieldMiss, 'X-Frame-Options: SAMEORIGIN'),
               'return_routing_miss_xfo' => str_starts_with($wReturnRoutingMiss, "HTTP/1.1 404 Not Found\r\n") && str_contains($wReturnRoutingMiss, 'X-Frame-Options: SAMEORIGIN'),
               'cold_empty_hit_200' => str_starts_with($wColdEmptyHit, "HTTP/1.1 200 OK\r\n"),
               'paused_miss_200' => str_starts_with($wPausedMiss, "HTTP/1.1 200 OK\r\n"),
               'replaced_miss_404' => str_starts_with($wReplacedMiss, "HTTP/1.1 404 Not Found\r\n") && str_ends_with($wReplacedMiss, "\r\n\r\ncustom-miss"),
               'testing_med_miss_404' => str_starts_with($wTestMedMiss, "HTTP/1.1 404 Not Found\r\n") && str_contains($wTestMedMiss, 'X-Frame-Options: SAMEORIGIN'),
               'testing_send_empty_200' => str_starts_with($wTestSendEmpty, "HTTP/1.1 200 OK\r\n"),
               'group_hit_has_both' => str_starts_with($wGrpHit, "HTTP/1.1 200 OK\r\n") && str_contains($wGrpHit, 'X-Root-O: 1') && str_contains($wGrpHit, 'X-Group-G: 1'),
               'group_miss_root_only' => str_starts_with($wGrpMiss, "HTTP/1.1 404 Not Found\r\n") && str_contains($wGrpMiss, 'X-Root-O: 1') && str_contains($wGrpMiss, 'X-Group-G') === false,
               'rewind_attempt1_ok' => str_starts_with($wAttempt1, "HTTP/1.1 200 OK\r\n"),
               'rewind_miss_rebased' => str_starts_with($wAttempt2Miss, "HTTP/1.1 404 Not Found\r\n") && str_contains($wAttempt2Miss, 'X-Attempt-2: 1') && str_contains($wAttempt2Miss, 'X-Attempt-1') === false,
            ])
            ->to->be([
               'cold_miss_404' => true,
               'warm_hit_200' => true,
               'warm_miss_404' => true,
               'wrong_method_404' => true,
               'direct_miss_404' => true,
               'mutated_body_200' => true,
               'mutated_header_200' => true,
               'mediated_miss_404' => true,
               'bare_empty_200' => true,
               'send_empty_unmed_200' => true,
               'end_empty_unmed_200' => true,
               'queued_unmed_200' => true,
               'prepared_unmed_200' => true,
               'type_unmed_200' => true,
               'guard_unmed_200' => true,
               'med_send_empty_200' => true,
               'med_mutated_header_200' => true,
               'pre_503_preserved' => true,
               'pre_body_preserved' => true,
               'nested_yield_miss_xfo' => true,
               'return_routing_miss_xfo' => true,
               'cold_empty_hit_200' => true,
               'paused_miss_200' => true,
               'replaced_miss_404' => true,
               'testing_med_miss_404' => true,
               'testing_send_empty_200' => true,
               'group_hit_has_both' => true,
               'group_miss_root_only' => true,
               'rewind_attempt1_ok' => true,
               'rewind_miss_rebased' => true,
            ])
            ->assert();

         // =================================================================
         // # 5. Item 19 & Item 20: Scoped health + Request::$listener & $serverPort
         // =================================================================
         $invalidHealths = [];
         foreach (['', 'no-slash'] as $bad) {
            try {
               new Listener(port: 18261, health: $bad);
               $invalidHealths[$bad] = 'accepted';
            }
            catch (InvalidArgumentException) {
               $invalidHealths[$bad] = 'rejected';
            }
         }
         $metricsCollision = 'accepted';
         try {
            new Configs(
               host: '127.0.0.1',
               port: 18260,
               workers: 1,
               metrics: '/m',
               Listeners: [new Listener(port: 18261, health: '/m')]
            );
         }
         catch (InvalidArgumentException) {
            $metricsCollision = 'rejected';
         }
         yield new Assertion(
            description: 'Listener rejects invalid health paths and Configs rejects listener health colliding with metrics',
         )
            ->expect(['invalid' => $invalidHealths, 'collision' => $metricsCollision])
            ->to->be(['invalid' => ['' => 'rejected', 'no-slash' => 'rejected'], 'collision' => 'rejected'])
            ->assert();

         // Secondary-only health: listener 0 off, listener 1 '/saude'
         $Server->configure(new Configs(
            host: '127.0.0.1',
            port: 18260,
            workers: 1,
            Listeners: [new Listener(port: 18261, health: '/saude')]
         ));
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res->send("app:L{$Req->listener}:P{$Req->serverPort}");
         $wL0Health = $RunWire("GET /saude HTTP/1.1\r\nHost: evil:9999\r\n\r\n", listener: 0);
         $wL1Health = $RunWire("GET /saude HTTP/1.1\r\nHost: evil:9999\r\n\r\n", listener: 1);
         $wL0App = $RunWire("GET /info HTTP/1.1\r\nHost: evil:9999\r\n\r\n", listener: 0);
         $wL1App = $RunWire("GET /info HTTP/1.1\r\nHost: evil:9999\r\n\r\n", listener: 1);

         // Primary-only health: listener 0 '/saude', listener 1 false (also verify Encoder_Testing parity)
         $Server->configure(new Configs(
            host: '127.0.0.1',
            port: 18260,
            workers: 1,
            health: '/saude',
            Listeners: [new Listener(port: 18261, health: false)]
         ));
         $wPrimL0 = $RunWire("GET /saude HTTP/1.1\r\nHost: localhost\r\n\r\n", listener: 0);
         $wPrimL1 = $RunWire("GET /saude HTTP/1.1\r\nHost: localhost\r\n\r\n", listener: 1);
         $wTestPrimL0 = $RunTesting("GET /saude HTTP/1.1\r\nHost: localhost\r\n\r\n", listener: 0);
         $wTestPrimL1 = $RunTesting("GET /saude HTTP/1.1\r\nHost: localhost\r\n\r\n", listener: 1);

         // Reload lifecycle: recall(), restore() (with and without legacy health key), transpose(), forfeit()
         $ReloadProbe = Closure::bind(static function (HTTP_Server_CLI $Srv): array {
            $recalled = $Srv->recall();
            $Srv->configure(new Configs(host: '127.0.0.1', port: 18268, workers: 1, health: '/newhealth'));
            $idxLegacy = $Srv->restore(
               ['host' => '127.0.0.1', 'port' => 18267, 'secure' => null],
               ['protocols' => 'Auto']
            );
            $legacyHealth = HTTP_Server_CLI::$healths === []
               ? HTTP_Server_CLI::$health
               : (HTTP_Server_CLI::$healths[$idxLegacy] ?? null);
            $legacyPort = HTTP_Server_CLI::$ports[$idxLegacy] ?? 0;

            $idxExplicit = $Srv->restore(
               ['host' => '127.0.0.1', 'port' => 18269, 'secure' => null],
               ['protocols' => 'Auto', 'health' => '/former']
            );
            $Srv->transpose($idxExplicit);
            $afterTranspose = [
               HTTP_Server_CLI::$health,
               HTTP_Server_CLI::$healths[0] ?? null,
               HTTP_Server_CLI::$healths[$idxExplicit] ?? null,
               HTTP_Server_CLI::$ports[0] ?? 0,
               HTTP_Server_CLI::$ports[$idxExplicit] ?? 0,
            ];
            $Srv->forfeit($idxExplicit);
            $forfeitedGone = isSet(HTTP_Server_CLI::$ports[$idxExplicit]) === false
               && isSet(HTTP_Server_CLI::$healths[$idxExplicit]) === false;

            return [
               'recalled_health' => $recalled['health'] ?? null,
               'legacy_health' => $legacyHealth,
               'legacy_port' => $legacyPort,
               'after_transpose' => $afterTranspose,
               'forfeited_gone' => $forfeitedGone,
            ];
         }, null, HTTP_Server_CLI::class);
         $ReloadSrv = new HTTP_Server_CLI(Modes::Test);
         $ReloadSrv->configure(new Configs(
            host: '127.0.0.1',
            port: 18260,
            workers: 1,
            health: '/saude',
            Listeners: [new Listener(port: 18261, health: false)]
         ));
         $reloadResult = $ReloadProbe($ReloadSrv);

         // Restore 18260/18261 port map for Request checks below
         $Server->configure(new Configs(
            host: '127.0.0.1',
            port: 18260,
            workers: 1,
            health: '/saude',
            Listeners: [new Listener(port: 18261, health: false)]
         ));

         // Request::assume(), Request::adopt(), Request::capture(), Request::clear(), Cache::compose() listener partition, and unbound synthetic Request
         $Synthetic = new Request;
         [$ConnL0] = $MakeConn(listener: 0, encrypted: false);
         [$ConnL1] = $MakeConn(listener: 1, encrypted: true);
         [$ConnL1Plain] = $MakeConn(listener: 1, encrypted: false);
         $Template = new Request;
         $rawGet = "GET /t HTTP/1.1\r\nHost: localhost\r\n\r\n";
         $Template->decode($ConnL1, $rawGet, strlen($rawGet));
         $ReqPlainL0 = new Request;
         $rawCache = "GET /cached HTTP/1.1\r\nHost: localhost\r\n\r\n";
         $ReqPlainL0->decode($ConnL0, $rawCache, strlen($rawCache));
         $ReqPlainL1 = new Request;
         $ReqPlainL1->decode($ConnL1Plain, $rawCache, strlen($rawCache));
         $cachePartitioned = Cache::compose($ReqPlainL0) !== Cache::compose($ReqPlainL1);
         $Assumed = new Request;
         $Assumed->assume($Template, $ConnL1);
         $Adopted = new Request;
         $Adopted->adopt($ConnL1, 'GET', '/h2', ['host' => 'localhost'], '', 1);
         $Snap = $Adopted->capture();
         $Cleared = clone $Assumed;
         Closure::bind(static function (Request $R): void {
            $R->clear();
         }, null, Request::class)($Cleared);
         $Scrubbed = clone $Assumed;
         $ScrubFn = (new ReflectionProperty(Encoder_::class, 'Scrub'))->getValue();
         if ($ScrubFn instanceof Closure) {
            $ScrubFn($Scrubbed);
         }

         yield new Assertion(
            description: 'Scoped health responds only on chosen listeners (including Encoder_Testing and reload lifecycle) and Request exposes listener + serverPort across decode, assume, adopt, capture, clear, scrub, and route cache',
         )
            ->expect([
               'sec_l0_is_app' => str_ends_with($wL0Health, "\r\n\r\napp:L0:P18260"),
               'sec_l1_is_health' => str_ends_with($wL1Health, "\r\n\r\n{\"status\":\"ok\"}"),
               'l0_app_port' => str_ends_with($wL0App, "\r\n\r\napp:L0:P18260"),
               'l1_app_port' => str_ends_with($wL1App, "\r\n\r\napp:L1:P18261"),
               'prim_l0_is_health' => str_ends_with($wPrimL0, "\r\n\r\n{\"status\":\"ok\"}"),
               'prim_l1_is_app' => str_ends_with($wPrimL1, "\r\n\r\napp:L1:P18261"),
               'test_prim_l0_is_health' => str_ends_with($wTestPrimL0, "\r\n\r\n{\"status\":\"ok\"}"),
               'test_prim_l1_is_app' => str_ends_with($wTestPrimL1, "\r\n\r\napp:L1:P18261"),
               'reload' => $reloadResult,
               'cache_partitioned' => $cachePartitioned,
               'synthetic_port' => [$Synthetic->listener, $Synthetic->serverPort],
               'assumed_port' => [$Assumed->listener, $Assumed->serverPort],
               'adopted_port' => [$Adopted->listener, $Adopted->serverPort],
               'captured_port' => [$Snap->listener, $Snap->serverPort],
               'cleared_port' => [$Cleared->listener, $Cleared->serverPort],
               'scrubbed_port' => [$Scrubbed->listener, $Scrubbed->serverPort],
            ])
            ->to->be([
               'sec_l0_is_app' => true,
               'sec_l1_is_health' => true,
               'l0_app_port' => true,
               'l1_app_port' => true,
               'prim_l0_is_health' => true,
               'prim_l1_is_app' => true,
               'test_prim_l0_is_health' => true,
               'test_prim_l1_is_app' => true,
               'reload' => [
                  'recalled_health' => '/saude',
                  'legacy_health' => '/newhealth',
                  'legacy_port' => 18267,
                  'after_transpose' => ['/former', '/former', '/newhealth', 18269, 18268],
                  'forfeited_gone' => true,
               ],
               'cache_partitioned' => true,
               'synthetic_port' => [0, 0],
               'assumed_port' => [1, 18261],
               'adopted_port' => [1, 18261],
               'captured_port' => [1, 18261],
               'cleared_port' => [0, 0],
               'scrubbed_port' => [0, 0],
            ])
            ->assert();
      }
      finally {
         foreach ($Live as $Conn) {
            try {
               $Conn->close();
            }
            catch (Throwable) {}
         }
         foreach ($Sockets as $S) {
            if (is_resource($S)) {
               @fclose($S);
            }
         }
         $RestoreDownloads($savedDownloads);
         if ($tempRoot !== null && is_dir($tempRoot)) {
            $Items = new RecursiveIteratorIterator(
               new RecursiveDirectoryIterator($tempRoot, FilesystemIterator::SKIP_DOTS),
               RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($Items as $Item) {
               if ($Item->isDir()) {
                  @rmdir($Item->getPathname());
               }
               else {
                  @unlink($Item->getPathname());
               }
            }
            @rmdir($tempRoot);
         }
         Timer::del();
         Cache::flush();
         Display::$segments = $savedDisplay;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $savedDecoders;
         TCP_Server_CLI::$ListenerProtocols = $savedListenerProtocols;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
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
         HTTP_Server_CLI::$protocols = $oldProtocols;
         HTTP_Server_CLI::$modes = $oldModes;
         HTTP_Server_CLI::$enableHTTP2 = $oldEnableH2;
         HTTP_Server_CLI::$health = $oldHealth;
         HTTP_Server_CLI::$healths = $oldHealths;
         HTTP_Server_CLI::$ports = $oldPorts;
         HTTP_Server_CLI::$metrics = $oldMetrics;
         HTTP_Server_CLI::$Access = $OldAccess;
         HTTP_Server_CLI::$Census = $OldCensus;
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($OldMiddlewares !== null) {
            SAPI::$Middlewares = $OldMiddlewares;
         }
         SAPI::$Environment = $OldEnvironment;
         Catcher::$Environment = $OldCatcher;
         Emitter::$Instance = $OldEmitter;
         Request::$maxBodyTime = $oldMaxBodyTime;
         Decoder_HTTP2::$maxRequestWallTime = $oldH2WallTime;
         Request::$allowedHosts = $oldAllowedHosts;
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
      }
   })
);
