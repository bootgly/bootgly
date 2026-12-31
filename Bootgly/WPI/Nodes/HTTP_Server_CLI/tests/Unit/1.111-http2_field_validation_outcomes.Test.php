<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * The exact outcome of every request-head check `Decoder_HTTP2::resolve()`
 * makes (RFC 9113 §8.2, §8.3) — and the order it makes them in.
 *
 * A malformed head is a stream error, `RST_STREAM(PROTOCOL_ERROR)` on its own
 * stream (§8.1.1); a well-formed head that fails a server policy gets a
 * canned response (`:status` 400/405/413/414/501); a valid one reaches the
 * application. Merging or reordering the validation passes changes which of
 * the three a request gets, so every check is pinned by its outcome, over a
 * real connection on a socket pair, one stream per request. The case sets the
 * two policies it measures against: a 10 MiB body cap
 * (`Request::$maxBodySize`, which a 20 MB declaration exceeds) and no host
 * allowlist (`Request::$allowedHosts`). Pinned (beyond the E2E
 * `HTTP2/2.3-validation`):
 *
 * - accepted: an HTAB inside a value, `te: trailers`, `content-length: 0`, a
 *   `host` without `:authority` — and two rows that pin open defects, each
 *   flipped by a fix of its defect: a `host` that differs from `:authority`
 *   (`:authority` wins — WPI COMPLIANCE DEC-7) and a `host` beside an empty
 *   `:authority` (`host` wins — WPI COMPLIANCE DEC-8);
 * - reset: DEL, NUL, CR, LF in a value, an HTAB in a pseudo-header value,
 *   an empty name, a duplicate `:method`/`:scheme`/`:path`/`:authority`, an
 *   unknown pseudo-header, a pseudo-header after a regular field,
 *   `keep-alive`, `proxy-connection`, `transfer-encoding`, `upgrade`, a
 *   non-digit, a negative, a plus-signed, an empty and a repeated
 *   `content-length` (equal or not), no authority at all, two `host` fields
 *   without `:authority`. The `content-length` requests leave their stream
 *   open, so `dispatch()`'s declared-length match — which at END_STREAM
 *   would reset some of them too — never runs: only the single, digit-only
 *   rule of `resolve()` can reset them;
 * - order: field checks run before the scheme, method, authority and size
 *   policies (a TRACE, an extension method, a 20 MB declared body or a
 *   userinfo authority carrying a malformed field is reset, not answered);
 *   the scheme check before the method policy; the method policy before the
 *   authority resolution; the authority grammar before the body cap, which an
 *   otherwise valid 20 MB declaration shows live (413). The 413 and the 400
 *   to the open 20 MB requests are each a HEADERS END_STREAM followed by
 *   `RST_STREAM(NO_ERROR)`: the client may stop sending and still read it.
 *
 * Not pinned here: a value that starts or ends with SP/HTAB (accepted today,
 * malformed under §8.2.1 — WPI COMPLIANCE DEC-6) and trailer fields
 * (validated only for pseudo-headers — WPI COMPLIANCE DEC-5).
 */
return new Test(
   description: 'HTTP/2 resolve(): every request-head check has its exact outcome — accepted, reset or answered — in a fixed order',
   test: new Assertions(Case: function (): Generator {
      // ! Statics this case writes — directly or through the encoder
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldEnvironment = SAPI::$Environment;
      $OldCatcher = Catcher::$Environment;
      $OldProtocols = HTTP_Server_CLI::$protocols;
      $oldHTTP2 = HTTP_Server_CLI::$enableHTTP2;
      $oldWallTime = Decoder_HTTP2::$maxRequestWallTime;
      $oldBodySize = Request::$maxBodySize;
      $oldAllowedHosts = Request::$allowedHosts;
      // ! No SIGALRM while this case runs: a pending one waits until the end
      $oldAlarm = pcntl_alarm(0);
      // ! The retained-byte ledger is worker-wide: prove the case gives back
      //   what it takes instead of asserting an absolute
      $entered = TCP_Server_CLI::$pendingBytes;

      $Sockets = [];
      $Connection = null;
      try {
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         // ! Plain connections: a TLS context an earlier suite left behind
         //   would make every socket pair start a handshake and close
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Encoder = new Encoder_Testing;
         TCP_Server_CLI::$Event = new ReflectionClass(Select::class)->newInstanceWithoutConstructor();
         HTTP_Server_CLI::$protocols = Protocols::Auto;
         HTTP_Server_CLI::$enableHTTP2 = true;
         HTTP_Server_CLI::$Response = new Response;
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Environment = Environments::Test;
         Catcher::$Environment = null;
         // ! What the application sees of an accepted request
         $seen = null;
         SAPI::$Handler = static function (Request $Request, Response $Response) use (&$seen): Response {
            $seen = [$Request->Header->get('x-a'), $Request->host];

            return $Response(body: 'answered');
         };
         Decoder_HTTP2::$maxRequestWallTime = 300;
         // ! The policies the rows measure against, whatever an earlier case
         //   left: a 10 MiB body cap (below the 20 MB declarations) and no
         //   host allowlist (every accepted host passes)
         Request::$maxBodySize = 10 * 1024 * 1024;
         Request::$allowedHosts = [];

         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not open a socket pair.');
         }
         [$Server, $Client] = $Pair;
         $Sockets = $Pair;
         stream_set_blocking($Server, false);
         stream_set_blocking($Client, false);
         $Connection = new Connection($Server, '127.0.0.1', 40109);

         // ! Client stream ids: each request opens the next odd one
         $stream = -1;
         $ClientHPACK = new HPACK;
         /**
          * Send one request head on its own stream and read what it got.
          *
          * @param array<int,array{string,string}> $fields
          *
          * @return array{frames: array<int,string>, seen: null|array<int,mixed>}
          */
         $Send = static function (array $fields, bool $end = true) use ($Client, $ClientHPACK, $Server, &$Connection, &$seen, &$stream): array {
            $stream += 2;
            $seen = null;
            $flags = $end ? HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM : HTTP2::FLAG_END_HEADERS;
            fwrite($Client, Frame::pack(HTTP2::FRAME_HEADERS, $flags, $stream, HPACK::encode($fields)));
            $Connection->reading($Server);

            $wire = '';
            while (($chunk = @fread($Client, 65_536)) !== false && $chunk !== '') {
               $wire .= $chunk;
            }
            $frames = [];
            $offset = 0;
            while (strlen($wire) - $offset >= 9) {
               $size = (ord($wire[$offset]) << 16) | (ord($wire[$offset + 1]) << 8) | ord($wire[$offset + 2]);
               $type = ord($wire[$offset + 3]);
               $flagged = ord($wire[$offset + 4]) & HTTP2::FLAG_END_STREAM ? ' END' : '';
               $id = ((ord($wire[$offset + 5]) & 0x7f) << 24) | (ord($wire[$offset + 6]) << 16)
                  | (ord($wire[$offset + 7]) << 8) | ord($wire[$offset + 8]);
               $payload = substr($wire, $offset + 9, $size);
               $offset += 9 + $size;

               $frames[] = match ($type) {
                  HTTP2::FRAME_RST_STREAM => "{$id} RST " . unpack('N', $payload)[1],
                  HTTP2::FRAME_GOAWAY => "{$id} GOAWAY",
                  HTTP2::FRAME_HEADERS => "{$id} HEADERS " . ($ClientHPACK->decode($payload, PHP_INT_MAX)[0][1] ?? '') . $flagged,
                  HTTP2::FRAME_DATA => "{$id} DATA {$payload}{$flagged}",
                  default => "{$id} TYPE {$type}",
               };
            }

            return ['frames' => $frames, 'seen' => $seen];
         };
         $Pseudo = static fn (string $method = 'GET', string $scheme = 'http', string $authority = 'localhost'): array => [
            [':method', $method],
            [':scheme', $scheme],
            [':path', '/check'],
            [':authority', $authority],
         ];
         $Bare = [
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/check'],
         ];
         $Answered = static fn (int $id, null|string $value, string $host): array => [
            'frames' => [
               "{$id} HEADERS 200",
               "{$id} DATA answered END",
            ],
            'seen' => [$value, $host],
         ];
         $Reset = static fn (int $id): array => [
            'frames' => ["{$id} RST 1"],
            'seen' => null,
         ];
         $Canned = static fn (int $id, string $status): array => [
            'frames' => ["{$id} HEADERS {$status} END"],
            'seen' => null,
         ];

         fwrite($Client, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $Connection->reading($Server);
         while (($chunk = @fread($Client, 65_536)) !== false && $chunk !== '') {
            // ! The server SETTINGS and its ACK
         }

         // # Accepted
         $accepted = [
            'htab inside a value' => $Send([...$Pseudo(), ['x-a', "a\tb"]]),
            'te: trailers' => $Send([...$Pseudo(), ['te', 'trailers']]),
            'content-length: 0' => $Send([...$Pseudo(), ['content-length', '0']]),
            'host differs from :authority' => $Send([...$Pseudo(), ['host', 'other.test']]),
            'host without :authority' => $Send([...$Bare, ['host', 'only.test']]),
            'host beside an empty :authority' => $Send([...$Pseudo(authority: ''), ['host', 'empty.test']]),
         ];

         yield new Assertion(
            description: 'accepted: HTAB inside a value, te: trailers, content-length 0, a lone host — and, pinning open defects DEC-7/DEC-8, a host beside a differing or an empty :authority'
         )
            ->expect($accepted, Op::Identical, [
               'htab inside a value' => $Answered(1, "a\tb", 'localhost'),
               'te: trailers' => $Answered(3, null, 'localhost'),
               'content-length: 0' => $Answered(5, null, 'localhost'),
               // ! Open defect WPI COMPLIANCE DEC-7 (`:authority` silently wins
               //   over a differing `host`): a fix of DEC-7 flips this row
               'host differs from :authority' => $Answered(7, null, 'localhost'),
               'host without :authority' => $Answered(9, null, 'only.test'),
               // ! Open defect WPI COMPLIANCE DEC-8 (an empty `:authority`
               //   yields to `host`): a fix of DEC-8 flips this row
               'host beside an empty :authority' => $Answered(11, null, 'empty.test'),
            ])
            ->assert();

         // # Reset: RST_STREAM(PROTOCOL_ERROR), the application never runs
         $reset = [
            'DEL in a value' => $Send([...$Pseudo(), ['x-a', "a\x7fb"]]),
            'NUL in a value' => $Send([...$Pseudo(), ['x-a', "a\x00b"]]),
            'CR in a value' => $Send([...$Pseudo(), ['x-a', "a\rb"]]),
            'LF in a value' => $Send([...$Pseudo(), ['x-a', "a\nb"]]),
            'HTAB in a pseudo-header value' => $Send([[':method', 'GET'], [':scheme', 'http'], [':path', "/a\tb"], [':authority', 'localhost']]),
            'empty name' => $Send([...$Pseudo(), ['', 'v']]),
            'duplicate :method' => $Send([...$Pseudo(), [':method', 'GET']]),
            'duplicate :scheme' => $Send([...$Pseudo(), [':scheme', 'http']]),
            'duplicate :path' => $Send([[':path', '/other'], ...$Pseudo()]),
            'duplicate :authority' => $Send([...$Pseudo(), [':authority', 'localhost']]),
            'unknown pseudo-header' => $Send([...$Pseudo(), [':status', '200']]),
            'pseudo-header after a regular field' => $Send([[':method', 'GET'], [':scheme', 'http'], ['x-a', 'v'], [':path', '/check'], [':authority', 'localhost']]),
            'keep-alive' => $Send([...$Pseudo(), ['keep-alive', 'timeout=5']]),
            'proxy-connection' => $Send([...$Pseudo(), ['proxy-connection', 'keep-alive']]),
            'transfer-encoding' => $Send([...$Pseudo(), ['transfer-encoding', 'chunked']]),
            'upgrade' => $Send([...$Pseudo(), ['upgrade', 'websocket']]),
            // ! Open streams (no END_STREAM): dispatch()'s declared-length
            //   match, which at END_STREAM would draw the same reset for some
            //   of these, never runs — only the single, digit-only rule of
            //   resolve() can reset them
            'non-digit content-length' => $Send([...$Pseudo('POST'), ['content-length', '1a']], false),
            'negative content-length' => $Send([...$Pseudo('POST'), ['content-length', '-1']], false),
            'plus-signed content-length' => $Send([...$Pseudo('POST'), ['content-length', '+1']], false),
            'empty content-length' => $Send([...$Pseudo('POST'), ['content-length', '']], false),
            'repeated equal content-length' => $Send([...$Pseudo('POST'), ['content-length', '0'], ['content-length', '0']], false),
            'conflicting content-length' => $Send([...$Pseudo('POST'), ['content-length', '0'], ['content-length', '1']], false),
            'no authority at all' => $Send($Bare),
            'two hosts without :authority' => $Send([...$Bare, ['host', 'a.test'], ['host', 'b.test']]),
         ];
         $expected = [];
         $id = 13;
         foreach ($reset as $label => $outcome) {
            $expected[$label] = $Reset($id);
            $id += 2;
         }

         yield new Assertion(
            description: 'reset: every malformed head draws RST_STREAM(PROTOCOL_ERROR) on its own stream and never reaches the application'
         )
            ->expect($reset, Op::Identical, $expected)
            ->assert();

         // # Order of the passes
         $ordered = [
            'TRACE with a forbidden field' => $Send([...$Pseudo('TRACE'), ['connection', 'close']]),
            'extension method with an uppercase name' => $Send([...$Pseudo('BREW'), ['X-A', 'v']]),
            '20 MB declared body with te: gzip' => $Send([...$Pseudo('POST'), ['content-length', '20971520'], ['te', 'gzip']], false),
            'userinfo authority with a DEL value' => $Send([...$Pseudo(authority: 'user@localhost'), ['x-a', "\x7f"]]),
            'TRACE over the wrong scheme' => $Send($Pseudo('TRACE', 'https')),
            'TRACE without any authority' => $Send([[':method', 'TRACE'], [':scheme', 'http'], [':path', '/check']]),
            'TRACE with a userinfo authority' => $Send($Pseudo('TRACE', authority: 'user@localhost')),
            '20 MB declared body alone' => $Send([...$Pseudo('POST'), ['content-length', '20971520']], false),
            '20 MB declared body with a userinfo authority' => $Send([...$Pseudo('POST', authority: 'user@localhost'), ['content-length', '20971520']], false),
         ];

         yield new Assertion(
            description: 'order: field checks, then scheme, then method policy, then authority, then the body cap'
         )
            ->expect($ordered, Op::Identical, [
               'TRACE with a forbidden field' => $Reset(61),
               'extension method with an uppercase name' => $Reset(63),
               '20 MB declared body with te: gzip' => $Reset(65),
               'userinfo authority with a DEL value' => $Reset(67),
               'TRACE over the wrong scheme' => $Reset(69),
               'TRACE without any authority' => $Canned(71, '501'),
               'TRACE with a userinfo authority' => $Canned(73, '501'),
               // ! The answer to a stream the client has not ended comes with
               //   RST_STREAM(NO_ERROR) (RFC 9113 §8.1). The first one also
               //   proves the body cap live, so the 400 after it proves the
               //   authority grammar runs first.
               '20 MB declared body alone' => ['frames' => [...$Canned(75, '413')['frames'], '75 RST 0'], 'seen' => null],
               '20 MB declared body with a userinfo authority' => ['frames' => [...$Canned(77, '400')['frames'], '77 RST 0'], 'seen' => null],
            ])
            ->assert();

         // @ Every rejection above was a stream error: the connection lives
         $Connection->close();
         $Connection = null;

         yield new Assertion(
            description: 'the connection outlived every rejection (no GOAWAY above) and its teardown returns every reservation'
         )
            ->expect(TCP_Server_CLI::$pendingBytes - $entered, Op::Identical, 0)
            ->assert();
      }
      finally {
         try {
            $Connection?->close();
         }
         catch (Throwable) {
            // Teardown only.
         }
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               fclose($Socket);
            }
         }
         Request::$allowedHosts = $oldAllowedHosts;
         Request::$maxBodySize = $oldBodySize;
         Decoder_HTTP2::$maxRequestWallTime = $oldWallTime;
         HTTP_Server_CLI::$protocols = $OldProtocols;
         HTTP_Server_CLI::$enableHTTP2 = $oldHTTP2;
         Catcher::$Environment = $OldCatcher;
         SAPI::$Environment = $OldEnvironment;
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
         if ($oldAlarm > 0) {
            pcntl_alarm($oldAlarm);
         }
      }
   })
);
