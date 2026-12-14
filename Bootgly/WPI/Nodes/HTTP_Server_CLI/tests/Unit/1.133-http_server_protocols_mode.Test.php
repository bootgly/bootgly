<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Logs\Data\Record;
use Bootgly\ACI\Logs\Handler;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Challenges;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2_Only;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * `HTTP_Server_CLI\Configs(protocols:)` drives the server's HTTP protocol
 * selection (`Auto`, `HTTP1`, `HTTP2`), ALPN offer, entry decoder, and
 * cleartext-only prior-knowledge enforcement (RFC 9113 §3.2/§3.3).
 */
return new Test(
   description: 'HTTP_Server_CLI protocols mode drives adopt(), Decoder_HTTP2_Only, and cleartext-only prior-knowledge',
   test: new Assertions(Case: function (): Generator {
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $SweepProp = new ReflectionProperty(Connections::class, 'sweep');
      $oldSweep = $SweepProp->getValue();
      $oldConnections = Connections::$Connections;
      $OldProtocols = TCP_Server_CLI::$Protocols;
      $OldHTTPProtocols = HTTP_Server_CLI::$protocols;
      $OldUpgrades = HTTP_Server_CLI::$Upgrades;
      $oldHTTP2 = HTTP_Server_CLI::$enableHTTP2;
      $oldHealth = HTTP_Server_CLI::$health;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldEnvironment = SAPI::$Environment;
      $OldCatcher = Catcher::$Environment;
      $OldTap = Logger::$Tap;
      $oldMaxBody = Request::$maxBodySize;
      $oldAlarm = pcntl_alarm(0);

      $Sockets = [];
      $Connections = [];
      $tempDirs = [];

      try {
         // @@ A) configure() / adopt() mapping across Auto, HTTP1, HTTP2 and re-configuration
         $Server = new HTTP_Server_CLI(Mode: Modes::Test);
         $SecureProp = new ReflectionProperty(TCP_Server_CLI::class, 'secure');

         $Server->configure(new HTTP_Server_CLI\Configs(
            host: '127.0.0.1',
            port: 0,
            workers: 1,
            secure: ['verify_peer' => false],
            protocols: Protocols::HTTP2
         ));
         /** @var null|array<string,mixed> $tlsH2 */
         $tlsH2 = $SecureProp->getValue($Server);

         yield assert(
            assertion: HTTP_Server_CLI::$protocols === Protocols::HTTP2
               && HTTP_Server_CLI::$enableHTTP2 === true
               && TCP_Server_CLI::$Decoder instanceof Decoder_HTTP2_Only
               && isSet(TCP_Server_CLI::$Protocols['h2'])
               && ($tlsH2['alpn_protocols'] ?? null) === 'h2',
            description: 'Protocols::HTTP2 sets Decoder_HTTP2_Only and TLS ALPN h2 — '
               . var_export([
                  HTTP_Server_CLI::$protocols->name,
                  TCP_Server_CLI::$Decoder::class,
                  $tlsH2['alpn_protocols'] ?? null,
               ], true)
         );

         // Re-configure the same server to HTTP1 (no sticky ALPN or Decoder_HTTP2_Only)
         $Server->configure(new HTTP_Server_CLI\Configs(
            host: '127.0.0.1',
            port: 0,
            workers: 1,
            secure: ['verify_peer' => false],
            protocols: Protocols::HTTP1
         ));
         /** @var null|array<string,mixed> $tlsH1 */
         $tlsH1 = $SecureProp->getValue($Server);

         yield assert(
            assertion: HTTP_Server_CLI::$protocols === Protocols::HTTP1
               && HTTP_Server_CLI::$enableHTTP2 === false
               && TCP_Server_CLI::$Decoder instanceof Decoder_
               && isSet(TCP_Server_CLI::$Protocols['h2']) === false
               && isSet($tlsH1['alpn_protocols']) === false,
            description: 'Protocols::HTTP1 restores Decoder_, unsets h2 ALPN installer and omits h2 ALPN — '
               . var_export([
                  HTTP_Server_CLI::$protocols->name,
                  HTTP_Server_CLI::$enableHTTP2,
                  TCP_Server_CLI::$Decoder::class,
               ], true)
         );

         // Re-configure to Auto (clears HTTP1, restores h2,http/1.1 ALPN)
         $Server->configure(new HTTP_Server_CLI\Configs(
            host: '127.0.0.1',
            port: 0,
            workers: 1,
            secure: ['verify_peer' => false],
            protocols: Protocols::Auto
         ));
         /** @var null|array<string,mixed> $tlsAuto */
         $tlsAuto = $SecureProp->getValue($Server);

         yield assert(
            assertion: HTTP_Server_CLI::$protocols === Protocols::Auto
               && HTTP_Server_CLI::$enableHTTP2 === true
               && TCP_Server_CLI::$Decoder instanceof Decoder_
               && isSet(TCP_Server_CLI::$Protocols['h2'])
               && ($tlsAuto['alpn_protocols'] ?? null) === 'h2,http/1.1',
            description: 'Protocols::Auto sets Decoder_ and TLS ALPN h2,http/1.1 — '
               . var_export([
                  HTTP_Server_CLI::$protocols->name,
                  $tlsAuto['alpn_protocols'] ?? null,
               ], true)
         );

         // Explicit user alpn_protocols is preserved under Protocols::Auto
         $Server->configure(new HTTP_Server_CLI\Configs(
            host: '127.0.0.1',
            port: 0,
            workers: 1,
            secure: ['verify_peer' => false, 'alpn_protocols' => 'http/1.1'],
            protocols: Protocols::Auto
         ));
         /** @var null|array<string,mixed> $tlsExplicit */
         $tlsExplicit = $SecureProp->getValue($Server);

         yield assert(
            assertion: ($tlsExplicit['alpn_protocols'] ?? null) === 'http/1.1',
            description: 'Explicit alpn_protocols in secure context is preserved'
         );

         // Legacy enableHTTP2: false maps cleanly to HTTP1 runtime state
         $Server->configure(new HTTP_Server_CLI\Configs(
            host: '127.0.0.1',
            port: 0,
            workers: 1,
            secure: ['verify_peer' => false],
            enableHTTP2: false
         ));

         yield assert(
            assertion: HTTP_Server_CLI::$protocols === Protocols::HTTP1
               && HTTP_Server_CLI::$enableHTTP2 === false
               && TCP_Server_CLI::$Decoder instanceof Decoder_
               && isSet(TCP_Server_CLI::$Protocols['h2']) === false,
            description: 'Legacy enableHTTP2: false configures HTTP1 runtime state'
         );

         // @@ Socket-pair setup for Decoder_HTTP2_Only + DEC-4 probes
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$Encoder = new Encoder_Testing;
         $ConnectionsStore = new Connections($Server);
         TCP_Server_CLI::$Event = new Select($ConnectionsStore);
         $SweepProp->setValue(null, 0);
         HTTP_Server_CLI::$Response = new Response;
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Environment = Environments::Test;
         Catcher::$Environment = null;
         SAPI::$Handler = static fn (Request $Request, Response $Response): Response =>
            $Response(body: "ok:{$Request->protocol}");

         $MakePair = static function () use (&$Sockets, &$Connections): array {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('Could not open a socket pair.');
            }
            [$ServerSocket, $ClientSocket] = $Pair;
            stream_set_blocking($ServerSocket, false);
            stream_set_blocking($ClientSocket, false);
            $Connection = new Connection($ServerSocket, '127.0.0.1', 41133);
            $Sockets[] = $ServerSocket;
            $Sockets[] = $ClientSocket;
            $Connections[] = $Connection;
            return [$ServerSocket, $ClientSocket, $Connection];
         };

         $ReadFrames = static function ($ClientSocket): array {
            $wire = '';
            while (($chunk = @fread($ClientSocket, 65536)) !== false && $chunk !== '') {
               $wire .= $chunk;
            }
            $Frames = [];
            $offset = 0;
            while (strlen($wire) - $offset >= 9) {
               $size = (ord($wire[$offset]) << 16) | (ord($wire[$offset + 1]) << 8) | ord($wire[$offset + 2]);
               if (strlen($wire) - $offset < 9 + $size) {
                  break;
               }
               $type = ord($wire[$offset + 3]);
               $payload = substr($wire, $offset + 9, $size);
               $offset += 9 + $size;
               $Frames[] = ['type' => $type, 'payload' => $payload];
            }
            return [$wire, $Frames];
         };

         // @@ B) Decoder_HTTP2_Only: >= 24-byte HTTP/1.1 request gets GOAWAY(PROTOCOL_ERROR)
         HTTP_Server_CLI::$protocols = Protocols::HTTP2;
         HTTP_Server_CLI::$enableHTTP2 = true;
         TCP_Server_CLI::$Decoder = new Decoder_HTTP2_Only;

         [$S1, $C1, $Conn1] = $MakePair();
         fwrite($C1, "GET / HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $Conn1->reading($S1);
         [$wire1, $Frames1] = $ReadFrames($C1);
         /** @var null|array{1:int,2:int} $goaway1 */
         $goaway1 = isset($Frames1[0]['payload']) && strlen($Frames1[0]['payload']) >= 8
            ? unpack('Nlast/Nerror', $Frames1[0]['payload'])
            : null;

         yield assert(
            assertion: $Conn1->Decoder instanceof Decoder_HTTP2
               && $Conn1->rejected === true
               && ($Frames1[0]['type'] ?? null) === HTTP2::FRAME_GOAWAY
               && ($goaway1['error'] ?? null) === Errors::Protocol->value
               && str_starts_with($wire1, 'HTTP/') === false,
            description: 'Decoder_HTTP2_Only answers HTTP/1.1 with GOAWAY(PROTOCOL_ERROR), never HTTP/1.1 400'
         );

         // @@ C) Decoder_HTTP2_Only: short (< 24 byte) invalid preface fails fast on read #1
         [$S2, $C2, $Conn2] = $MakePair();
         fwrite($C2, "GET / HTTP/1.0\r\n\r\n");
         $Conn2->reading($S2);
         [$wire2, $Frames2] = $ReadFrames($C2);
         /** @var null|array{1:int,2:int} $goaway2 */
         $goaway2 = isset($Frames2[0]['payload']) && strlen($Frames2[0]['payload']) >= 8
            ? unpack('Nlast/Nerror', $Frames2[0]['payload'])
            : null;

         yield assert(
            assertion: $Conn2->rejected === true
               && ($Frames2[0]['type'] ?? null) === HTTP2::FRAME_GOAWAY
               && ($goaway2['error'] ?? null) === Errors::Protocol->value,
            description: 'Decoder_HTTP2_Only fails fast with GOAWAY(PROTOCOL_ERROR) on < 24-byte non-preface'
         );

         // @@ D) Decoder_HTTP2_Only: valid split preface (10 + 14) succeeds
         [$S3, $C3, $Conn3] = $MakePair();
         fwrite($C3, substr(HTTP2::PREFACE, 0, 10));
         $Conn3->reading($S3);
         $rejectedMid = $Conn3->rejected;
         fwrite($C3, substr(HTTP2::PREFACE, 10) . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $Conn3->reading($S3);
         [, $Frames3] = $ReadFrames($C3);

         yield assert(
            assertion: $rejectedMid === false
               && $Conn3->rejected === false
               && ($Frames3[0]['type'] ?? null) === HTTP2::FRAME_SETTINGS,
            description: 'Decoder_HTTP2_Only accepts a valid 10+14 split preface and emits SETTINGS'
         );

         // @@ D2) Decoder_HTTP2_Only refuses TLS prior-knowledge when ALPN did not select h2 (DEC-4 parity)
         [$S3b, $C3b, $Conn3b] = $MakePair();
         $Conn3b->encrypted = true;
         fwrite($C3b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $Conn3b->reading($S3b);
         [$wire3b, $Frames3b] = $ReadFrames($C3b);
         /** @var null|array<string,int> $goaway3b */
         $goaway3b = isset($Frames3b[0]['payload']) && strlen($Frames3b[0]['payload']) >= 8
            ? unpack('Nlast/Nerror', $Frames3b[0]['payload'])
            : null;

         yield assert(
            assertion: $Conn3b->Decoder === null
               && $Conn3b->rejected === true
               && ($Frames3b[0]['type'] ?? null) === HTTP2::FRAME_GOAWAY
               && ($goaway3b['error'] ?? null) === Errors::Protocol->value
               && str_starts_with($wire3b, 'HTTP/') === false,
            description: 'Decoder_HTTP2_Only rejects TLS connection without h2 ALPN using GOAWAY(PROTOCOL_ERROR)'
         );

         // @@ E) DEC-4: TLS connection (encrypted = true) never triggers cleartext prior-knowledge probe
         HTTP_Server_CLI::$protocols = Protocols::Auto;
         HTTP_Server_CLI::$enableHTTP2 = true;
         TCP_Server_CLI::$Decoder = new Decoder_;

         [$S4, $C4, $Conn4] = $MakePair();
         $Conn4->encrypted = true;
         fwrite($C4, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $Conn4->reading($S4);
         [$wire4] = $ReadFrames($C4);

         yield assert(
            assertion: ($Conn4->Decoder instanceof Decoder_HTTP2) === false
               && $Conn4->rejected === true
               && str_starts_with($wire4, 'HTTP/1.1 505'),
            description: 'DEC-4: TLS connection (encrypted=true) sending full preface stays HTTP/1.1 (505)'
         );

         // Split preface starting with "PRI" on encrypted=true also never triggers h2c sniff carry
         [$S5, $C5, $Conn5] = $MakePair();
         $Conn5->encrypted = true;
         fwrite($C5, 'PRI');
         $Conn5->reading($S5);
         fwrite($C5, " * HTTP/2.0\r\n\r\nSM\r\n\r\n");
         $Conn5->reading($S5);
         [$wire5] = $ReadFrames($C5);

         yield assert(
            assertion: ($Conn5->Decoder instanceof Decoder_HTTP2) === false
               && $Conn5->rejected === true
               && str_starts_with($wire5, 'HTTP/1.1 505'),
            description: 'DEC-4: TLS connection sending split PRI preface stays HTTP/1.1 (505)'
         );

         // Pin Decoder_::decode() carry skip branch on 'PRI' (TLS allocates Request into decoded; cleartext returns early)
         [$S5b, , $Conn5b] = $MakePair();
         $Conn5b->encrypted = true;
         $PackageTLS = new class($Conn5b) extends TCPPackages {};
         $DecoderTLS = new Decoder_;
         $stateTLS = $DecoderTLS->decode($PackageTLS, 'PRI', 3);
         $decodedTLS = $PackageTLS->decoded;
         $PackageTLS->Buffers->release();

         [$S5c, , $Conn5c] = $MakePair();
         $Conn5c->encrypted = false;
         $PackageClear = new class($Conn5c) extends TCPPackages {};
         $DecoderClear = new Decoder_;
         $stateClear = $DecoderClear->decode($PackageClear, 'PRI', 3);
         $decodedClear = $PackageClear->decoded;
         $PackageClear->Buffers->release();

         yield assert(
            assertion: $stateTLS === States::Incomplete
               && $decodedTLS instanceof Request
               && $stateClear === States::Incomplete
               && $decodedClear === null,
            description: 'Decoder_::decode() bypasses h2c sniff early-return on TLS (decoded=Request vs cleartext decoded=null)'
         );

         // Cleartext control (encrypted=false) still upgrades to HTTP/2 under Protocols::Auto
         [$S6, $C6, $Conn6] = $MakePair();
         $Conn6->encrypted = false;
         fwrite($C6, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $Conn6->reading($S6);
         [, $Frames6] = $ReadFrames($C6);

         yield assert(
            assertion: $Conn6->Decoder instanceof Decoder_HTTP2
               && $Conn6->rejected === false
               && ($Frames6[0]['type'] ?? null) === HTTP2::FRAME_SETTINGS,
            description: 'Cleartext control under Protocols::Auto upgrades prior knowledge to Decoder_HTTP2'
         );

         // @@ F) Legacy direct static override HTTP_Server_CLI::$enableHTTP2 = false still blocks h2c probe
         HTTP_Server_CLI::$protocols = Protocols::Auto;
         HTTP_Server_CLI::$enableHTTP2 = false;
         [$S7, $C7, $Conn7] = $MakePair();
         fwrite($C7, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $Conn7->reading($S7);
         [$wire7] = $ReadFrames($C7);

         yield assert(
            assertion: ($Conn7->Decoder instanceof Decoder_HTTP2) === false
               && $Conn7->rejected === true
               && str_starts_with($wire7, 'HTTP/1.1 505'),
            description: 'Legacy direct static $enableHTTP2=false still disables cleartext h2c probe'
         );

         // @@ G) Auto-TLS exchange() ALPN branching across Auto, HTTP1, HTTP2, and legacy $enableHTTP2=false
         $tempDir = sys_get_temp_dir() . '/bootgly-protocols-exchange-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '/';
         mkdir($tempDir, 0775, true);
         $tempDirs[] = $tempDir;
         $AutoTLS = new AutoTLS(domains: ['probe.test'], email: 'probe@probe.test', path: $tempDir);
         $AutoTLS->forge();

         $ExchangeMethod = new ReflectionMethod(HTTP_Server_CLI::class, 'exchange');
         $RunExchange = static function (null|Protocols $mode, bool $legacyHTTP2 = true) use ($AutoTLS, $ExchangeMethod, $SecureProp): array {
            TCP_Server_CLI::$context = [];
            $Server = new HTTP_Server_CLI(Mode: Modes::Test);
            if ($mode !== null) {
               $Server->configure(new HTTP_Server_CLI\Configs(
                  host: '127.0.0.1',
                  port: 0,
                  workers: 1,
                  AutoTLS: $AutoTLS,
                  protocols: $mode
               ));
            }
            else {
               $Server->configure(new HTTP_Server_CLI\Configs(
                  host: '127.0.0.1',
                  port: 0,
                  workers: 1,
                  AutoTLS: $AutoTLS,
                  enableHTTP2: $legacyHTTP2
               ));
            }
            $exchanged = $ExchangeMethod->invoke($Server);
            /** @var null|array<string,mixed> $secure */
            $secure = $SecureProp->getValue($Server);
            $context = TCP_Server_CLI::$context;

            return [$exchanged, $secure['alpn_protocols'] ?? null, $context['ssl']['alpn_protocols'] ?? null];
         };

         $exAuto = $RunExchange(Protocols::Auto);
         $exHTTP1 = $RunExchange(Protocols::HTTP1);
         $exHTTP2 = $RunExchange(Protocols::HTTP2);
         $exLegacyFalse = $RunExchange(null, false);
         $AutoTLS->retire();

         yield assert(
            assertion: $exAuto === [true, 'h2,http/1.1', 'h2,http/1.1']
               && $exHTTP1 === [true, null, null]
               && $exHTTP2 === [true, 'h2', 'h2']
               && $exLegacyFalse === [true, null, null],
            description: 'Auto-TLS exchange() propagates ALPN per protocol mode (Auto/HTTP1/HTTP2/legacy false) — '
               . var_export([$exAuto, $exHTTP1, $exHTTP2, $exLegacyFalse], true)
         );

         // @@ H) booting() HTTP/2 maxConnectionBodySize warning obeys Protocols::HTTP1 vs HTTP2 vs legacy $enableHTTP2=false
         $messages = [];
         Logger::$Tap = new class ($messages) extends Handler {
            /** @var array<int,string> */
            private array $captured;

            /** @param array<int,string> $messages */
            public function __construct (array &$messages)
            {
               parent::__construct();
               $this->captured = &$messages;
            }

            protected function write (string $formatted, Record $Record): bool
            {
               $this->captured[] = $Record->message;
               return true;
            }
         };
         $BootServer = new HTTP_Server_CLI(Mode: Modes::Test);
         $BootServer->configure(new HTTP_Server_CLI\Configs(host: '127.0.0.1', port: 0, workers: 1));
         $BootServer->on(Events::RequestReceived, static fn (Request $R, Response $Res): Response => $Res(body: 'ok'));
         HTTP_Server_CLI::$Upgrades = [];
         $BootMethod = new ReflectionMethod(HTTP_Server_CLI::class, 'booting');
         Request::$maxBodySize = Decoder_HTTP2::$maxConnectionBodySize + 1024;

         $HasWarning = static function () use (&$messages, $BootMethod, $BootServer): bool {
            $messages = [];
            $BootMethod->invoke($BootServer);
            foreach ($messages as $message) {
               if (str_contains($message, 'maxConnectionBodySize')) {
                  return true;
               }
            }
            return false;
         };

         HTTP_Server_CLI::$protocols = Protocols::HTTP1;
         HTTP_Server_CLI::$enableHTTP2 = false;
         $warnHTTP1 = $HasWarning();

         HTTP_Server_CLI::$protocols = Protocols::HTTP2;
         HTTP_Server_CLI::$enableHTTP2 = true;
         $warnHTTP2 = $HasWarning();

         HTTP_Server_CLI::$protocols = Protocols::Auto;
         HTTP_Server_CLI::$enableHTTP2 = false;
         $warnLegacyFalse = $HasWarning();

         yield assert(
            assertion: $warnHTTP1 === false && $warnHTTP2 === true && $warnLegacyFalse === false,
            description: 'booting() suppresses maxConnectionBodySize warning in HTTP1 / enableHTTP2=false and emits it in HTTP2'
         );
      }
      finally {
         $Erase = static function (string $target) use (&$Erase): void {
            if (is_link($target) || is_file($target)) {
               @unlink($target);
               return;
            }
            if (is_dir($target) === false) {
               return;
            }
            foreach (array_diff((array) scandir($target), ['.', '..']) as $entry) {
               $Erase("{$target}/{$entry}");
            }
            @rmdir($target);
         };
         foreach ($tempDirs as $tempDir) {
            $Erase($tempDir);
         }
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
               @fclose($Socket);
            }
         }

         Catcher::$Environment = $OldCatcher;
         SAPI::$Environment = $OldEnvironment;
         Logger::$Tap = $OldTap;
         Request::$maxBodySize = $oldMaxBody;
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($OldMiddlewares !== null) {
            SAPI::$Middlewares = $OldMiddlewares;
         }
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         $SweepProp->setValue(null, $oldSweep);
         Connections::$Connections = $oldConnections;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         TCP_Server_CLI::$Protocols = $OldProtocols;
         HTTP_Server_CLI::$protocols = $OldHTTPProtocols;
         HTTP_Server_CLI::$Upgrades = $OldUpgrades;
         HTTP_Server_CLI::$enableHTTP2 = $oldHTTP2;
         HTTP_Server_CLI::$health = $oldHealth;
         Challenges::configure(null);
         if ($OldRequest !== null) {
            HTTP_Server_CLI::$Request = $OldRequest;
         }
         if ($OldResponse !== null) {
            HTTP_Server_CLI::$Response = $OldResponse;
         }
         if ($OldRouter !== null) {
            HTTP_Server_CLI::$Router = $OldRouter;
         }
         if ($oldAlarm > 0) {
            pcntl_alarm($oldAlarm);
         }
      }
   })
);
