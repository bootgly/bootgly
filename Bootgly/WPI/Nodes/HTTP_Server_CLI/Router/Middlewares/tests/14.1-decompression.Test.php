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
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Reader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Decompression;


return new Test(
   description: 'Decompression validates config, ignores uncompressed requests, inflates gzip/x-gzip/deflate/layered/multi-chunk multi-member bodies, and syncs Request headers',
   test: new Assertions(Case: function (): Generator {
      // !
      $makeRequest = static function (
         string $method = 'POST',
         array $headers = [],
         string $body = ''
      ): Request {
         $Request = new Request;
         $Request->method = $method;
         foreach ($headers as [$name, $value]) {
            $Request->Header->append($name, $value);
         }
         $length = strlen($body);
         $Request->Body->raw = $body;
         $Request->Body->length = $length;
         $Request->Body->downloaded = $length;

         return $Request;
      };

      $pass = static function (object $Request, object $Response): object {
         /** @var Request $Request */
         /** @var Response $Response */
         return $Response(code: 200, body: (string) $Request->Body->raw);
      };

      // @ Constructor defaults and coding normalization
      $Default = new Decompression;
      yield new Assertion(
         description: 'Default configuration exposes 1 MiB maxSize, null maxRatio, 1 layer, and gzip/deflate',
         fallback: json_encode([
            'maxSize' => $Default->maxSize,
            'maxRatio' => $Default->maxRatio,
            'maxLayers' => $Default->maxLayers,
            'encodings' => $Default->encodings,
         ])
      )
         ->expect(
            $Default->maxSize === 1_048_576
            && $Default->maxRatio === null
            && $Default->maxLayers === 1
            && $Default->encodings === ['gzip', 'deflate']
         )
         ->to->be(true)
         ->assert();

      $Normalized = new Decompression(
         maxSize: 0,
         maxRatio: 0.5,
         maxLayers: 3,
         encodings: ['GZIP', ' x-gzip ', 'deflate', 'DEFLATE']
      );
      yield new Assertion(
         description: 'Constructor normalizes and deduplicates encodings (mapping x-gzip to gzip) and accepts boundary limits',
         fallback: json_encode([
            'maxSize' => $Normalized->maxSize,
            'maxRatio' => $Normalized->maxRatio,
            'maxLayers' => $Normalized->maxLayers,
            'encodings' => $Normalized->encodings,
         ])
      )
         ->expect(
            $Normalized->maxSize === 0
            && $Normalized->maxRatio === 0.5
            && $Normalized->maxLayers === 3
            && $Normalized->encodings === ['gzip', 'deflate']
         )
         ->to->be(true)
         ->assert();

      // @ Identity-only allowlist via process(): permits identity and refuses gzip with Accept-Encoding: identity
      $IdentityOnly = new Decompression(encodings: ['identity']);
      $IdentityAllowedResponse = new Response;
      $IdentityAllowedRequest = $makeRequest(
         method: 'POST',
         headers: [['Content-Encoding', 'identity']],
         body: 'plain'
      );
      $IdentityOnly->process($IdentityAllowedRequest, $IdentityAllowedResponse, $pass);

      $IdentityRefusedResponse = new Response;
      $IdentityOnly->process(
         $makeRequest(method: 'POST', headers: [['Content-Encoding', 'gzip']], body: (string) gzencode('nope')),
         $IdentityRefusedResponse,
         $pass
      );
      yield new Assertion(
         description: 'encodings: [identity] passes identity and refuses gzip with 415 + Accept-Encoding: identity',
         fallback: json_encode([
            'encodings' => $IdentityOnly->encodings,
            'allowedCode' => $IdentityAllowedResponse->code,
            'allowedEnc' => $IdentityAllowedRequest->Header->get('Content-Encoding'),
            'refusedCode' => $IdentityRefusedResponse->code,
            'refusedAccept' => $IdentityRefusedResponse->Header->get('Accept-Encoding'),
         ])
      )
         ->expect(
            $IdentityOnly->encodings === ['identity']
            && $IdentityAllowedResponse->code === 200
            && $IdentityAllowedRequest->Header->get('Content-Encoding') === null
            && $IdentityRefusedResponse->code === 415
            && $IdentityRefusedResponse->Header->get('Accept-Encoding') === 'identity'
         )
         ->to->be(true)
         ->assert();

      // @ Extreme maxLayers & maxSize (PHP_INT_MAX) never overflow int->float
      $HugeLayers = new Decompression(maxLayers: PHP_INT_MAX);
      $HugeLayersRequest = $makeRequest(
         method: 'POST',
         headers: [['Content-Encoding', 'gzip']],
         body: (string) gzencode('max-int-ok')
      );
      $HugeLayersResponse = new Response;
      $HugeLayers->process($HugeLayersRequest, $HugeLayersResponse, $pass);

      $HugeLayersFloodResponse = new Response;
      $HugeLayers->process(
         $makeRequest(method: 'POST', headers: [['Content-Encoding', str_repeat(',', 17) . 'gzip']], body: (string) gzencode('x')),
         $HugeLayersFloodResponse,
         $pass
      );

      $HugeSize = new Decompression(maxSize: PHP_INT_MAX);
      $HugeSizeRequest = $makeRequest(
         method: 'POST',
         headers: [['Content-Encoding', 'gzip']],
         body: (string) gzencode('max-size-ok')
      );
      $HugeSizeResponse = new Response;
      $HugeSize->process($HugeSizeRequest, $HugeSizeResponse, $pass);
      yield new Assertion(
         description: 'PHP_INT_MAX maxLayers and maxSize construct and process cleanly without int->float overflow while keeping empty-element cap',
         fallback: json_encode([
            'hugeLayers' => [$HugeLayersResponse->code, $HugeLayersRequest->Body->raw],
            'hugeLayersFlood' => $HugeLayersFloodResponse->code,
            'hugeSize' => [$HugeSizeResponse->code, $HugeSizeRequest->Body->raw],
         ])
      )
         ->expect(
            $HugeLayersResponse->code === 200
            && $HugeLayersRequest->Body->raw === 'max-int-ok'
            && $HugeLayersFloodResponse->code === 415
            && $HugeSizeResponse->code === 200
            && $HugeSizeRequest->Body->raw === 'max-size-ok'
         )
         ->to->be(true)
         ->assert();

      // @ Invalid constructor arguments throw InvalidArgumentException
      $invalidFactories = [
         'negative maxSize' => static fn (): Decompression => new Decompression(maxSize: -1),
         'zero maxRatio' => static fn (): Decompression => new Decompression(maxRatio: 0),
         'negative maxRatio' => static fn (): Decompression => new Decompression(maxRatio: -2.5),
         'NaN maxRatio' => static fn (): Decompression => new Decompression(maxRatio: NAN),
         'INF maxRatio' => static fn (): Decompression => new Decompression(maxRatio: INF),
         'zero maxLayers' => static fn (): Decompression => new Decompression(maxLayers: 0),
         'empty encodings' => static fn (): Decompression => new Decompression(encodings: []),
         'empty string encoding' => static fn (): Decompression => new Decompression(encodings: ['']),
         'non-string encoding' => static fn (): Decompression => new Decompression(encodings: [123]),
         'unsupported br' => static fn (): Decompression => new Decompression(encodings: ['br']),
         'unsupported zstd' => static fn (): Decompression => new Decompression(encodings: ['zstd']),
         'parameterized token' => static fn (): Decompression => new Decompression(encodings: ['gzip;q=1']),
      ];
      $rejected = [];
      foreach ($invalidFactories as $label => $factory) {
         try {
            $factory();
         }
         catch (InvalidArgumentException) {
            $rejected[] = $label;
         }
      }
      yield new Assertion(
         description: 'All invalid constructor configurations throw InvalidArgumentException',
         fallback: json_encode(['expected' => count($invalidFactories), 'rejected' => $rejected])
      )
         ->expect(count($rejected) === count($invalidFactories))
         ->to->be(true)
         ->assert();

      // @ Fast path when Content-Encoding is absent (including lightweight doubles)
      $createMocks = require __DIR__ . '/0.mock.php';
      [$MockRequest, $MockResponse] = $createMocks(requestProps: ['method' => 'POST']);
      $passedMock = false;
      $Default->process($MockRequest, $MockResponse, static function (object $Request, object $Response) use (&$passedMock): object {
         $passedMock = true;

         return $Response;
      });
      yield new Assertion(
         description: 'Requests without Content-Encoding pass straight through to next()',
         fallback: json_encode(['passed' => $passedMock])
      )
         ->expect($passedMock)
         ->to->be(true)
         ->assert();

      $PlainRequest = $makeRequest(
         method: 'POST',
         headers: [['Content-Length', '5']],
         body: 'hello'
      );
      $PlainResponse = new Response;
      $Default->process($PlainRequest, $PlainResponse, $pass);
      yield new Assertion(
         description: 'Fast path leaves Request Body and Content-Length untouched',
         fallback: json_encode(['code' => $PlainResponse->code, 'body' => $PlainResponse->Body->raw])
      )
         ->expect($PlainResponse->code === 200 && $PlainResponse->Body->raw === 'hello')
         ->to->be(true)
         ->assert();

      // @ Identity-only Content-Encoding (including empty body, streaming multipart, and repeated identity)
      $IdentityRequest = $makeRequest(
         method: 'POST',
         headers: [
            ['Content-Encoding', 'identity'],
            ['Content-Length', '4'],
         ],
         body: 'ping'
      );
      $IdentityResponse = new Response;
      $Default->process($IdentityRequest, $IdentityResponse, $pass);
      yield new Assertion(
         description: 'Identity encoding strips Content-Encoding and passes payload unmodified',
         fallback: json_encode([
            'code' => $IdentityResponse->code,
            'body' => $IdentityRequest->Body->raw,
            'enc' => $IdentityRequest->Header->get('Content-Encoding'),
            'len' => $IdentityRequest->Header->get('Content-Length'),
         ])
      )
         ->expect(
            $IdentityResponse->code === 200
            && $IdentityRequest->Body->raw === 'ping'
            && $IdentityRequest->Header->get('Content-Encoding') === null
            && $IdentityRequest->Header->get('Content-Length') === '4'
         )
         ->to->be(true)
         ->assert();

      $StreamingIdentityRequest = $makeRequest(
         method: 'POST',
         headers: [['Content-Encoding', 'identity']],
         body: ''
      );
      $StreamingIdentityRequest->Body->streaming = true;
      $StreamingIdentityResponse = new Response;
      $Default->process($StreamingIdentityRequest, $StreamingIdentityResponse, $pass);
      yield new Assertion(
         description: 'Streaming multipart with Content-Encoding: identity strips Content-Encoding and passes through',
         fallback: json_encode([
            'code' => $StreamingIdentityResponse->code,
            'enc' => $StreamingIdentityRequest->Header->get('Content-Encoding'),
         ])
      )
         ->expect($StreamingIdentityResponse->code === 200 && $StreamingIdentityRequest->Header->get('Content-Encoding') === null)
         ->to->be(true)
         ->assert();

      $Layered = new Decompression(maxLayers: 3);
      $EmptyIdentityRequest = $makeRequest(
         method: 'POST',
         headers: [['Content-Encoding', 'identity, identity']],
         body: ''
      );
      $EmptyIdentityResponse = new Response;
      $Layered->process($EmptyIdentityRequest, $EmptyIdentityResponse, $pass);
      yield new Assertion(
         description: 'Repeated identity encoding on an empty body passes through when maxLayers allows it',
         fallback: json_encode(['code' => $EmptyIdentityResponse->code])
      )
         ->expect($EmptyIdentityResponse->code === 200 && $EmptyIdentityRequest->Header->get('Content-Encoding') === null)
         ->to->be(true)
         ->assert();

      // @ Gzip decompression, stale cache invalidation, and header synchronization
      $JSON = '{"ok":true,"count":42}';
      $gzip = (string) gzencode($JSON);
      $GzipRequest = $makeRequest(
         method: 'POST',
         headers: [
            ['Content-Type', 'application/json'],
            ['Content-Encoding', ',  GZIP ,'],
            ['Content-Length', (string) strlen($gzip)],
         ],
         body: $gzip
      );
      $GzipRequest->Body->input = '{"stale":true}';
      $GzipRequest->fields = ['stale' => '1'];
      $GzipResponse = new Response;
      $preBodyInput = 'unset';
      $preFields = ['unset'];
      $Default->process($GzipRequest, $GzipResponse, static function (object $Request, object $Response) use (&$preBodyInput, &$preFields): object {
         /** @var Request $Request */
         /** @var Response $Response */
         $preBodyInput = $Request->Body->input;
         $preFields = $Request->fields;

         return $Response(code: 200, body: (string) $Request->Body->raw);
      });
      $parsed = $GzipRequest->input();
      yield new Assertion(
         description: 'Gzip inflates JSON, resets cached input/fields, removes Content-Encoding, and updates Content-Length',
         fallback: json_encode([
            'code' => $GzipResponse->code,
            'raw' => $GzipRequest->Body->raw,
            'length' => $GzipRequest->Body->length,
            'downloaded' => $GzipRequest->Body->downloaded,
            'enc' => $GzipRequest->Header->get('Content-Encoding'),
            'len' => $GzipRequest->Header->get('Content-Length'),
            'preBodyInput' => $preBodyInput,
            'preFields' => $preFields,
            'parsed' => $parsed,
         ])
      )
         ->expect(
            $GzipResponse->code === 200
            && $GzipRequest->Body->raw === $JSON
            && $GzipRequest->Body->length === strlen($JSON)
            && $GzipRequest->Body->downloaded === strlen($JSON)
            && $GzipRequest->Header->get('Content-Encoding') === null
            && $GzipRequest->Header->get('Content-Length') === (string) strlen($JSON)
            && $preBodyInput === null
            && $preFields === ['ok' => true, 'count' => 42]
            && $parsed === ['ok' => true, 'count' => 42]
         )
         ->to->be(true)
         ->assert();

      // @ Missing Content-Length (e.g. chunked / HTTP/2) is never fabricated
      $NoLenRequest = $makeRequest(
         method: 'POST',
         headers: [['Content-Encoding', 'x-gzip']],
         body: (string) gzencode('chunked-body')
      );
      $NoLenResponse = new Response;
      $Default->process($NoLenRequest, $NoLenResponse, $pass);
      yield new Assertion(
         description: 'x-gzip normalizes to gzip and does not invent Content-Length when none existed',
         fallback: json_encode([
            'code' => $NoLenResponse->code,
            'raw' => $NoLenRequest->Body->raw,
            'len' => $NoLenRequest->Header->get('Content-Length'),
         ])
      )
         ->expect(
            $NoLenResponse->code === 200
            && $NoLenRequest->Body->raw === 'chunked-body'
            && $NoLenRequest->Header->get('Content-Length') === null
         )
         ->to->be(true)
         ->assert();

      // @ x-gzip in constructor encodings accepts gzip on wire
      $XGzipConfigured = new Decompression(encodings: ['x-gzip']);
      $XGzipConfiguredRequest = $makeRequest(
         method: 'POST',
         headers: [['Content-Encoding', 'gzip']],
         body: (string) gzencode('aliased')
      );
      $XGzipConfiguredResponse = new Response;
      $XGzipConfigured->process($XGzipConfiguredRequest, $XGzipConfiguredResponse, $pass);
      yield new Assertion(
         description: 'Configuring encodings: [x-gzip] accepts Content-Encoding: gzip',
         fallback: json_encode(['code' => $XGzipConfiguredResponse->code, 'raw' => $XGzipConfiguredRequest->Body->raw])
      )
         ->expect($XGzipConfiguredResponse->code === 200 && $XGzipConfiguredRequest->Body->raw === 'aliased')
         ->to->be(true)
         ->assert();

      // @ RFC 1950 zlib deflate
      $deflate = (string) gzcompress('zlib-deflate-payload');
      $DeflateRequest = $makeRequest(
         method: 'POST',
         headers: [
            ['Content-Encoding', 'deflate'],
            ['Content-Length', (string) strlen($deflate)],
         ],
         body: $deflate
      );
      $DeflateResponse = new Response;
      $Default->process($DeflateRequest, $DeflateResponse, $pass);
      yield new Assertion(
         description: 'Deflate decodes strict RFC 1950 zlib streams and updates Content-Length',
         fallback: json_encode(['code' => $DeflateResponse->code, 'raw' => $DeflateRequest->Body->raw])
      )
         ->expect(
            $DeflateResponse->code === 200
            && $DeflateRequest->Body->raw === 'zlib-deflate-payload'
            && $DeflateRequest->Header->get('Content-Length') === '20'
         )
         ->to->be(true)
         ->assert();

      // @ Reverse application order across multiple layers (opt-in maxLayers: 3) and Header::adopt() path
      $deflateThenGzip = (string) gzencode((string) gzcompress('layered-a'));
      $LayeredDupRequest = $makeRequest(
         method: 'POST',
         body: $deflateThenGzip
      );
      $LayeredDupRequest->Header->adopt(['content-encoding' => 'deflate, gzip']);
      $LayeredDupResponse = new Response;
      $Layered->process($LayeredDupRequest, $LayeredDupResponse, $pass);
      yield new Assertion(
         description: 'Adopted Header map (deflate, gzip) under maxLayers: 3 peels outer gzip then inner deflate',
         fallback: json_encode([
            'code' => $LayeredDupResponse->code,
            'raw' => $LayeredDupRequest->Body->raw,
            'enc' => $LayeredDupRequest->Header->get('Content-Encoding'),
         ])
      )
         ->expect(
            $LayeredDupResponse->code === 200
            && $LayeredDupRequest->Body->raw === 'layered-a'
            && $LayeredDupRequest->Header->get('Content-Encoding') === null
         )
         ->to->be(true)
         ->assert();

      $gzipThenDeflate = (string) gzcompress((string) gzencode('layered-b'));
      $ReverseRequest = $makeRequest(
         method: 'POST',
         headers: [['Content-Encoding', 'gzip, identity, deflate']],
         body: $gzipThenDeflate
      );
      $ReverseResponse = new Response;
      $Layered->process($ReverseRequest, $ReverseResponse, $pass);
      yield new Assertion(
         description: 'Comma-separated gzip, identity, deflate peels deflate then skips identity then peels gzip',
         fallback: json_encode(['code' => $ReverseResponse->code, 'raw' => $ReverseRequest->Body->raw])
      )
         ->expect($ReverseResponse->code === 200 && $ReverseRequest->Body->raw === 'layered-b')
         ->to->be(true)
         ->assert();

      // @ Concatenated multi-member gzip up to 16 members (200 B incompressible each — kills $consumed -> $size mutant)
      $incompressible = static function (string $seed, int $bytes): string {
         $out = '';
         $counter = 0;
         while (strlen($out) < $bytes) {
            $out .= hash('sha512', "{$seed}:{$counter}", true);
            $counter++;
         }

         return substr($out, 0, $bytes);
      };
      $concat = '';
      $expectedConcat = '';
      for ($i = 0; $i < 16; $i++) {
         $piece = $incompressible("member-{$i}", 200);
         $expectedConcat .= $piece;
         $concat .= (string) gzencode($piece);
      }
      $MultiMemberRequest = $makeRequest(
         method: 'POST',
         headers: [['Content-Encoding', 'gzip']],
         body: $concat
      );
      $MultiMemberResponse = new Response;
      $Default->process($MultiMemberRequest, $MultiMemberResponse, $pass);
      yield new Assertion(
         description: 'Concatenated gzip streams up to 16 incompressible 200 B members decode completely',
         fallback: json_encode(['code' => $MultiMemberResponse->code, 'match' => $MultiMemberRequest->Body->raw === $expectedConcat])
      )
         ->expect($MultiMemberResponse->code === 200 && $MultiMemberRequest->Body->raw === $expectedConcat)
         ->to->be(true)
         ->assert();

      // @ Multi-chunk multi-member gzip across MIN_CHUNK_SIZE (32 B) — pins $offset = $memberStart + $read
      $memberA = $incompressible('member-a', 4096);
      $memberB = $incompressible('member-b', 4096);
      $multiChunkMultiMember = (string) gzencode($memberA) . (string) gzencode($memberB);
      // maxSize: 16_384 -> chunkSize = intdiv(16_384, 512) = 32 (MIN_CHUNK_SIZE); each member spans > 125 chunks
      $MinChunkLimit = new Decompression(maxSize: 16_384);
      $MultiChunkRequest = $makeRequest(
         method: 'POST',
         headers: [['Content-Encoding', 'gzip']],
         body: $multiChunkMultiMember
      );
      $MultiChunkResponse = new Response;
      $MinChunkLimit->process($MultiChunkRequest, $MultiChunkResponse, $pass);
      yield new Assertion(
         description: 'Multi-chunk multi-member incompressible gzip across MIN_CHUNK_SIZE (32 B) preserves exact bytes',
         fallback: json_encode([
            'code' => $MultiChunkResponse->code,
            'compressedLen' => strlen($multiChunkMultiMember),
            'decodedLen' => $MultiChunkRequest->Body->length,
            'match' => $MultiChunkRequest->Body->raw === $memberA . $memberB,
         ])
      )
         ->expect(
            $MultiChunkResponse->code === 200
            && strlen($multiChunkMultiMember) > 8_000
            && $MultiChunkRequest->Body->raw === $memberA . $memberB
         )
         ->to->be(true)
         ->assert();

      // @ Legitimate 1 MiB incompressible AND mixed ASCII+binary payloads pass maxInput and leaky-bucket overhead guards
      $fullRandom = $incompressible('full-1mib', 1_048_576);
      $fullRandomGzip = (string) gzencode($fullRandom);
      $FullRandomRequest = $makeRequest(
         method: 'POST',
         headers: [['Content-Encoding', 'gzip']],
         body: $fullRandomGzip
      );
      $FullRandomResponse = new Response;
      $Default->process($FullRandomRequest, $FullRandomResponse, $pass);

      // Mixed non-repeating hex + binary 1 MiB (causes local per-slice Huffman skew > 16 KiB under monotonic tracking)
      $mixedPlain = '';
      $mixCounter = 0;
      while (strlen($mixedPlain) < 1_048_576) {
         $hex = '';
         while (strlen($hex) < 12_288) {
            $hex .= hash('sha512', "hex:{$mixCounter}");
            $mixCounter++;
         }
         $bin = '';
         while (strlen($bin) < 4_096) {
            $bin .= hash('sha512', "bin:{$mixCounter}", true);
            $mixCounter++;
         }
         $mixedPlain .= substr($hex, 0, 12_288) . substr($bin, 0, 4_096);
      }
      $mixedPlain = substr($mixedPlain, 0, 1_048_576);
      $MixedGzipRequest = $makeRequest(
         method: 'POST',
         headers: [['Content-Encoding', 'gzip']],
         body: (string) gzencode($mixedPlain, 6)
      );
      $MixedGzipResponse = new Response;
      $Default->process($MixedGzipRequest, $MixedGzipResponse, $pass);
      $MixedDeflateRequest = $makeRequest(
         method: 'POST',
         headers: [['Content-Encoding', 'deflate']],
         body: (string) gzcompress($mixedPlain, 6)
      );
      $MixedDeflateResponse = new Response;
      $Default->process($MixedDeflateRequest, $MixedDeflateResponse, $pass);

      // Skewed hex + 24 KiB binary block boundary compressed with memory=9 under maxSize=262_144 (kills 1x credit mutant)
      $hex65K = '';
      $skewCounter = 0;
      while (strlen($hex65K) < 65_000) {
         $hex65K .= hash('sha512', "skew-hex:{$skewCounter}");
         $skewCounter++;
      }
      $hex65K = substr($hex65K, 0, 65_000);
      $skewPlain = $hex65K . $incompressible('skew-bin', 24_576) . $hex65K;
      $SkewGzipCtx = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 9, 'memory' => 9]);
      $skewGzip = $SkewGzipCtx !== false ? (string) deflate_add($SkewGzipCtx, $skewPlain, ZLIB_FINISH) : '';
      $SkewDeflateCtx = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9, 'memory' => 9]);
      $skewDeflate = $SkewDeflateCtx !== false ? (string) deflate_add($SkewDeflateCtx, $skewPlain, ZLIB_FINISH) : '';
      $Cap256K = new Decompression(maxSize: 262_144);
      $SkewGzipRequest = $makeRequest(method: 'POST', headers: [['Content-Encoding', 'gzip']], body: $skewGzip);
      $SkewGzipResponse = new Response;
      $Cap256K->process($SkewGzipRequest, $SkewGzipResponse, $pass);
      $SkewDeflateRequest = $makeRequest(method: 'POST', headers: [['Content-Encoding', 'deflate']], body: $skewDeflate);
      $SkewDeflateResponse = new Response;
      $Cap256K->process($SkewDeflateRequest, $SkewDeflateResponse, $pass);

      yield new Assertion(
         description: 'Full 1 MiB incompressible, mixed ASCII+binary, and skewed mem=9 gzip/deflate payloads pass maxInput and 2x-credit deficit guards with exact bytes',
         fallback: json_encode([
            'random' => [$FullRandomResponse->code, $FullRandomRequest->Body->length],
            'mixedGzip' => [$MixedGzipResponse->code, $MixedGzipRequest->Body->length],
            'mixedDeflate' => [$MixedDeflateResponse->code, $MixedDeflateRequest->Body->length],
            'skewGzip' => [$SkewGzipResponse->code, $SkewGzipRequest->Body->length],
            'skewDeflate' => [$SkewDeflateResponse->code, $SkewDeflateRequest->Body->length],
         ])
      )
         ->expect(
            $FullRandomResponse->code === 200
            && $FullRandomRequest->Body->raw === $fullRandom
            && $MixedGzipResponse->code === 200
            && $MixedGzipRequest->Body->raw === $mixedPlain
            && $MixedDeflateResponse->code === 200
            && $MixedDeflateRequest->Body->raw === $mixedPlain
            && $SkewGzipResponse->code === 200
            && $SkewGzipRequest->Body->raw === $skewPlain
            && $SkewDeflateResponse->code === 200
            && $SkewDeflateRequest->Body->raw === $skewPlain
         )
         ->to->be(true)
         ->assert();

      // @ Multi-layer edge contracts: identity+gzip ($firstCompressed), INTERMEDIATE_FLOOR (>4x within 4 KiB), and double-encoded incompressible <= maxSize
      $Layered2 = new Decompression(maxLayers: 2);
      $rep64K = str_repeat('R', 65_536);
      $IdentityPlusGzipRequest = $makeRequest(
         method: 'POST',
         headers: [['Content-Encoding', 'identity, gzip']],
         body: (string) gzencode($rep64K)
      );
      $IdentityPlusGzipResponse = new Response;
      $Layered2->process($IdentityPlusGzipRequest, $IdentityPlusGzipResponse, $pass);

      // Small double-encoded payload whose outer->inner expands > 4x while staying under INTERMEDIATE_FLOOR (4096 B)
      $smallDoublePlain = str_repeat('A', 200_000);
      $smallDoubleInner = (string) gzcompress($smallDoublePlain);
      $smallDoubleOuter = (string) gzencode($smallDoubleInner);
      $SmallDoubleRequest = $makeRequest(
         method: 'POST',
         headers: [['Content-Encoding', 'deflate, gzip']],
         body: $smallDoubleOuter
      );
      $SmallDoubleResponse = new Response;
      $Layered2->process($SmallDoubleRequest, $SmallDoubleResponse, $pass);

      // 100 B incompressible payload double-encoded (inner = 111 B > maxSize = 100 B) must pass with maxRatio: null AND loose maxRatio: 10
      $rand100 = $incompressible('r100', 100);
      $rand100Double = (string) gzencode((string) gzcompress($rand100));
      $Exact100Layered = new Decompression(maxSize: 100, maxLayers: 2);
      $Rand100Request = $makeRequest(
         method: 'POST',
         headers: [['Content-Encoding', 'deflate, gzip']],
         body: $rand100Double
      );
      $Rand100Response = new Response;
      $Exact100Layered->process($Rand100Request, $Rand100Response, $pass);

      $Exact100RatioLayered = new Decompression(maxSize: 100, maxRatio: 10, maxLayers: 2);
      $Rand100RatioRequest = $makeRequest(
         method: 'POST',
         headers: [['Content-Encoding', 'deflate, gzip']],
         body: $rand100Double
      );
      $Rand100RatioResponse = new Response;
      $Exact100RatioLayered->process($Rand100RatioRequest, $Rand100RatioResponse, $pass);

      $rand101Double = (string) gzencode((string) gzcompress($incompressible('r101', 101)));
      $Rand101Response = new Response;
      $Exact100Layered->process(
         $makeRequest(method: 'POST', headers: [['Content-Encoding', 'deflate, gzip']], body: $rand101Double),
         $Rand101Response,
         $pass
      );
      $Rand101RatioResponse = new Response;
      $Exact100RatioLayered->process(
         $makeRequest(method: 'POST', headers: [['Content-Encoding', 'deflate, gzip']], body: $rand101Double),
         $Rand101RatioResponse,
         $pass
      );

      // maxSize: 0 with loose maxRatio: 10 and maxLayers: 2 on valid double-encoded empty stream must pass
      $ZeroRatioLayered = new Decompression(maxSize: 0, maxRatio: 10, maxLayers: 2);
      $ZeroRatioRequest = $makeRequest(
         method: 'POST',
         headers: [['Content-Encoding', 'deflate, gzip']],
         body: (string) gzencode((string) gzcompress(''))
      );
      $ZeroRatioResponse = new Response;
      $ZeroRatioLayered->process($ZeroRatioRequest, $ZeroRatioResponse, $pass);

      yield new Assertion(
         description: 'Multi-layer identity+gzip (64 KiB), INTERMEDIATE_FLOOR (>4x under 4 KiB), and double-encoded incompressible/empty pass with null and loose maxRatio while 101 B fails 413',
         fallback: json_encode([
            'identityGzip' => [$IdentityPlusGzipResponse->code, $IdentityPlusGzipRequest->Body->length],
            'smallDouble' => [$SmallDoubleResponse->code, strlen($smallDoubleOuter), strlen($smallDoubleInner), $SmallDoubleRequest->Body->length],
            'rand100' => [$Rand100Response->code, $Rand100Request->Body->raw === $rand100],
            'rand100Ratio' => [$Rand100RatioResponse->code, $Rand100RatioRequest->Body->raw === $rand100],
            'rand101' => [$Rand101Response->code, $Rand101RatioResponse->code],
            'zeroRatio' => [$ZeroRatioResponse->code, $ZeroRatioRequest->Body->raw],
         ])
      )
         ->expect(
            $IdentityPlusGzipResponse->code === 200
            && $IdentityPlusGzipRequest->Body->raw === $rep64K
            && $SmallDoubleResponse->code === 200
            && strlen($smallDoubleInner) > strlen($smallDoubleOuter) * 4
            && $SmallDoubleRequest->Body->raw === $smallDoublePlain
            && $Rand100Response->code === 200
            && $Rand100Request->Body->raw === $rand100
            && $Rand100RatioResponse->code === 200
            && $Rand100RatioRequest->Body->raw === $rand100
            && $Rand101Response->code === 413
            && $Rand101RatioResponse->code === 413
            && $ZeroRatioResponse->code === 200
            && $ZeroRatioRequest->Body->raw === ''
         )
         ->to->be(true)
         ->assert();

      // @ Valid empty compressed streams (gzip/deflate) and maxSize: 0
      $ZeroMax = new Decompression(maxSize: 0);
      $EmptyGzipRequest = $makeRequest(
         method: 'POST',
         headers: [
            ['Content-Encoding', 'gzip'],
            ['Content-Length', (string) strlen((string) gzencode(''))],
         ],
         body: (string) gzencode('')
      );
      $EmptyGzipResponse = new Response;
      $ZeroMax->process($EmptyGzipRequest, $EmptyGzipResponse, $pass);
      yield new Assertion(
         description: 'Valid empty gzip stream decodes to empty string even with maxSize: 0',
         fallback: json_encode([
            'code' => $EmptyGzipResponse->code,
            'raw' => $EmptyGzipRequest->Body->raw,
            'len' => $EmptyGzipRequest->Header->get('Content-Length'),
         ])
      )
         ->expect(
            $EmptyGzipResponse->code === 200
            && $EmptyGzipRequest->Body->raw === ''
            && $EmptyGzipRequest->Body->length === 0
            && $EmptyGzipRequest->Header->get('Content-Length') === '0'
         )
         ->to->be(true)
         ->assert();

      // @ HEAD without payload removes Content-Encoding and continues
      $HeadRequest = $makeRequest(
         method: 'HEAD',
         headers: [['Content-Encoding', 'gzip']],
         body: ''
      );
      $HeadResponse = new Response;
      $Default->process($HeadRequest, $HeadResponse, $pass);
      yield new Assertion(
         description: 'HEAD with Content-Encoding: gzip and empty body strips Content-Encoding and proceeds',
         fallback: json_encode([
            'code' => $HeadResponse->code,
            'enc' => $HeadRequest->Header->get('Content-Encoding'),
         ])
      )
         ->expect($HeadResponse->code === 200 && $HeadRequest->Header->get('Content-Encoding') === null)
         ->to->be(true)
         ->assert();

      // @ Streamed HTTP/2 request without Content-Encoding or with `identity` passes
      //   through cleanly, invalid coding returns 415, and real compression (`gzip`)
      //   still throws LogicException (R1-09)
      $StreamPassReq = $makeRequest(method: 'POST', headers: [['Content-Type', 'application/grpc']], body: '');
      $StreamPassReq->Body->attach(new Reader(1_048_576));
      $StreamPassRes = new Response;
      $StreamNext = static fn (object $Req, object $Res): object => $Res(code: 200, body: 'streamed-ok');
      $Default->process($StreamPassReq, $StreamPassRes, $StreamNext);

      $StreamIdentReq = $makeRequest(
         method: 'POST',
         headers: [['Content-Type', 'application/grpc'], ['Content-Encoding', 'identity']],
         body: ''
      );
      $StreamIdentReq->Body->attach(new Reader(1_048_576));
      $StreamIdentRes = new Response;
      $Default->process($StreamIdentReq, $StreamIdentRes, $StreamNext);

      $StreamBadReq = $makeRequest(
         method: 'POST',
         headers: [['Content-Type', 'application/grpc'], ['Content-Encoding', 'br']],
         body: ''
      );
      $StreamBadReq->Body->attach(new Reader(1_048_576));
      $StreamBadRes = new Response;
      $Default->process($StreamBadReq, $StreamBadRes, $StreamNext);

      $StreamFailReq = $makeRequest(
         method: 'POST',
         headers: [['Content-Type', 'application/grpc'], ['Content-Encoding', 'gzip']],
         body: ''
      );
      $StreamFailReq->Body->attach(new Reader(1_048_576));
      $streamThrew = '';
      try {
         $Default->process($StreamFailReq, new Response, $StreamNext);
      }
      catch (LogicException $E) {
         $streamThrew = $E->getMessage();
      }
      yield new Assertion(
         description: 'Streamed request passes through without Content-Encoding and with identity, returns 415 on invalid coding, and throws LogicException on gzip',
         fallback: json_encode([
            'passCode' => $StreamPassRes->code,
            'identCode' => $StreamIdentRes->code,
            'identEnc' => $StreamIdentReq->Header->get('Content-Encoding'),
            'badCode' => $StreamBadRes->code,
            'failMsg' => $streamThrew,
         ])
      )
         ->expect(
            $StreamPassRes->code === 200
            && $StreamPassRes->Body->raw === 'streamed-ok'
            && $StreamIdentRes->code === 200
            && $StreamIdentRes->Body->raw === 'streamed-ok'
            && $StreamIdentReq->Header->get('Content-Encoding') === null
            && $StreamBadRes->code === 415
            && str_contains($streamThrew, 'Decompression')
         )
         ->to->be(true)
         ->assert();
   })
);
