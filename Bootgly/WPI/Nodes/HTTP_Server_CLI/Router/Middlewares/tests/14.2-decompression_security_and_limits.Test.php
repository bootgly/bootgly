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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Decompression;


return new Test(
   description: 'Decompression rejects malformed/empty/disallowed/over-depth encodings (415), invalid/raw/truncated/corrupt-trailer/empty-block streams (400), and size/ratio/layered/input/JSON bombs (413) with bounded peak RAM',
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

      $buildBomb = static function (int $encoding, int $plainBytes): string {
         $Context = deflate_init($encoding, ['level' => 9]);
         if ($Context === false) {
            throw new RuntimeException('Failed to init deflate context');
         }

         $chunk = str_repeat("\0", 1_048_576);
         $compressed = '';
         $remaining = $plainBytes;
         while ($remaining > 0) {
            $take = min(1_048_576, $remaining);
            $slice = $take === 1_048_576 ? $chunk : substr($chunk, 0, $take);
            $remaining -= $take;
            $compressed .= (string) deflate_add($Context, $slice, $remaining === 0 ? ZLIB_FINISH : ZLIB_NO_FLUSH);
         }

         return $compressed;
      };

      $warnings = [];
      $previousAsync = function_exists('pcntl_async_signals') ? pcntl_async_signals(true) : null;
      set_error_handler(static function (
         int $level,
         string $message
      ) use (&$warnings): bool {
         $warnings[] = [$level, $message];

         return true;
      }, E_ALL);

      try {
         // @ 415 Unsupported Media Type — unknown, disallowed, malformed, empty, over-depth, streaming
         $Default = new Decompression;
         $Layered3 = new Decompression(maxLayers: 3);
         $called415 = 0;
         $nextGuard415 = static function (object $Request, object $Response) use (&$called415): object {
            $called415++;

            return $Response(code: 200);
         };

         $cases415 = [
            'br' => 'br',
            'zstd' => 'zstd',
            'lz4' => 'lz4',
            'empty' => '',
            'spaces-only' => '   ',
            'params' => 'gzip;q=1.0',
            'space-list' => 'gzip deflate',
            'quoted' => '"gzip"',
            'slash' => 'gzip/',
            'comma-only' => ',',
            'blank-list' => ',   ,',
            'default-rejects-2-layers' => 'deflate, gzip',
            'default-rejects-identity-plus-gzip' => 'identity, gzip',
            'empty-element-flood-17' => str_repeat(',', 17) . 'gzip',
         ];
         $failed415 = [];
         $validPayload = (string) gzencode('ok');
         foreach ($cases415 as $label => $header) {
            $Request = $makeRequest(
               method: 'POST',
               headers: [['Content-Encoding', $header]],
               body: $validPayload
            );
            $Response = new Response;
            $Default->process($Request, $Response, $nextGuard415);
            if (
               $Response->code !== 415
               || $Response->Body->raw !== 'Unsupported Media Type'
               || $Response->Header->get('Accept-Encoding') !== 'gzip, deflate'
            ) {
               $failed415[$label] = [$Response->code, $Response->Header->get('Accept-Encoding')];
            }
         }

         // Adopted empty Content-Encoding and 20 repeated empty header lines + gzip must also return 415
         $AdoptedEmptyRequest = $makeRequest(method: 'POST', body: 'plain');
         $AdoptedEmptyRequest->Header->adopt(['content-encoding' => '']);
         $AdoptedEmptyResponse = new Response;
         $Default->process($AdoptedEmptyRequest, $AdoptedEmptyResponse, $nextGuard415);
         if (
            $AdoptedEmptyResponse->code !== 415
            || $AdoptedEmptyResponse->Body->raw !== 'Unsupported Media Type'
            || $AdoptedEmptyResponse->Header->get('Accept-Encoding') !== 'gzip, deflate'
         ) {
            $failed415['adopted-empty'] = [$AdoptedEmptyResponse->code, $AdoptedEmptyResponse->Header->get('Accept-Encoding')];
         }

         $RepeatedEmptyRequest = $makeRequest(method: 'POST', body: $validPayload);
         $RepeatedEmptyRequest->Header->adopt(['content-encoding' => array_merge(array_fill(0, 20, ''), ['gzip'])]);
         $RepeatedEmptyResponse = new Response;
         $Default->process($RepeatedEmptyRequest, $RepeatedEmptyResponse, $nextGuard415);
         if (
            $RepeatedEmptyResponse->code !== 415
            || $RepeatedEmptyResponse->Body->raw !== 'Unsupported Media Type'
            || $RepeatedEmptyResponse->Header->get('Accept-Encoding') !== 'gzip, deflate'
         ) {
            $failed415['repeated-empty-20'] = [$RepeatedEmptyResponse->code, $RepeatedEmptyResponse->Header->get('Accept-Encoding')];
         }

         // Excess layers under opt-in maxLayers: 3 (counting identity)
         foreach (['gzip, gzip, gzip, gzip', 'gzip, identity, gzip, identity'] as $idx => $chain) {
            $OverLayerResponse = new Response;
            $Layered3->process(
               $makeRequest(method: 'POST', headers: [['Content-Encoding', $chain]], body: $validPayload),
               $OverLayerResponse,
               $nextGuard415
            );
            if (
               $OverLayerResponse->code !== 415
               || $OverLayerResponse->Body->raw !== 'Unsupported Media Type'
               || $OverLayerResponse->Header->get('Accept-Encoding') !== 'gzip, deflate'
            ) {
               $failed415["maxLayers3-over-{$idx}"] = [$OverLayerResponse->code, $OverLayerResponse->Header->get('Accept-Encoding')];
            }
         }

         yield new Assertion(
            description: 'Empty, unsupported, malformed, repeated-empty (20), comma-flood (17), and over-layer Content-Encoding headers return 415 with Accept-Encoding and never call next()',
            fallback: json_encode(['failed' => $failed415, 'called' => $called415])
         )
            ->expect($failed415 === [] && $called415 === 0)
            ->to->be(true)
            ->assert();

         // Boundary: 16 leading commas and 16 empty header lines stay within MAX_EMPTY_ELEMENTS
         $MaxEmptyOkRequest = $makeRequest(
            method: 'POST',
            headers: [['Content-Encoding', str_repeat(',', 16) . 'gzip']],
            body: (string) gzencode('edge-ok')
         );
         $MaxEmptyOkResponse = new Response;
         $Default->process($MaxEmptyOkRequest, $MaxEmptyOkResponse, static fn ($Req, $Res): object => $Res(code: 200));

         $MaxEmptyLinesRequest = $makeRequest(method: 'POST', body: (string) gzencode('lines-ok'));
         $MaxEmptyLinesRequest->Header->adopt(['content-encoding' => array_merge(array_fill(0, 16, ''), ['gzip'])]);
         $MaxEmptyLinesResponse = new Response;
         $Default->process($MaxEmptyLinesRequest, $MaxEmptyLinesResponse, static fn ($Req, $Res): object => $Res(code: 200));
         yield new Assertion(
            description: 'Sixteen ignored empty list elements or header lines stay within RFC 9110 tolerance and decode',
            fallback: json_encode([
               'commas' => [$MaxEmptyOkResponse->code, $MaxEmptyOkRequest->Body->raw],
               'lines' => [$MaxEmptyLinesResponse->code, $MaxEmptyLinesRequest->Body->raw],
            ])
         )
            ->expect(
               $MaxEmptyOkResponse->code === 200
               && $MaxEmptyOkRequest->Body->raw === 'edge-ok'
               && $MaxEmptyLinesResponse->code === 200
               && $MaxEmptyLinesRequest->Body->raw === 'lines-ok'
            )
            ->to->be(true)
            ->assert();

         // Custom allowlist rejects gzip & x-gzip with tailored Accept-Encoding; HEAD+br & streaming gzip fail closed
         $DeflateOnly = new Decompression(encodings: ['deflate']);
         $DisallowedGzipResponse = new Response;
         $DeflateOnly->process(
            $makeRequest(method: 'POST', headers: [['Content-Encoding', 'gzip']], body: $validPayload),
            $DisallowedGzipResponse,
            $nextGuard415
         );
         $DisallowedXGzipResponse = new Response;
         $DeflateOnly->process(
            $makeRequest(method: 'POST', headers: [['Content-Encoding', 'x-gzip']], body: $validPayload),
            $DisallowedXGzipResponse,
            $nextGuard415
         );
         $HeadBrResponse = new Response;
         $Default->process(
            $makeRequest(method: 'HEAD', headers: [['Content-Encoding', 'br']], body: ''),
            $HeadBrResponse,
            $nextGuard415
         );
         $StreamingRequest = $makeRequest(method: 'POST', headers: [['Content-Encoding', 'gzip']], body: $validPayload);
         $StreamingRequest->Body->streaming = true;
         $StreamingResponse = new Response;
         $Default->process($StreamingRequest, $StreamingResponse, $nextGuard415);

         yield new Assertion(
            description: 'Allowlist gating (deflate-only rejects gzip/x-gzip), HEAD with br, and streaming multipart with gzip all return 415',
            fallback: json_encode([
               'gzip' => [$DisallowedGzipResponse->code, $DisallowedGzipResponse->Header->get('Accept-Encoding')],
               'xGzip' => [$DisallowedXGzipResponse->code, $DisallowedXGzipResponse->Header->get('Accept-Encoding')],
               'headBr' => $HeadBrResponse->code,
               'streaming' => $StreamingResponse->code,
               'called' => $called415,
            ])
         )
            ->expect(
               $DisallowedGzipResponse->code === 415
               && $DisallowedGzipResponse->Header->get('Accept-Encoding') === 'deflate'
               && $DisallowedXGzipResponse->code === 415
               && $DisallowedXGzipResponse->Header->get('Accept-Encoding') === 'deflate'
               && $HeadBrResponse->code === 415
               && $StreamingResponse->code === 415
               && $called415 === 0
            )
            ->to->be(true)
            ->assert();

         // @ 400 Bad Request — empty non-HEAD, non-empty corrupt HEAD, corrupt/truncated/flipped trailers, raw RFC 1951, trailing junk, >16 members, empty-block/FNAME floods
         $validZlib = (string) gzcompress('zlib-valid-payload');
         $validGzip = (string) gzencode('gzip-valid-payload');
         $members17 = str_repeat((string) gzencode('m'), 17);

         // 1-bit checksum / ISIZE / Adler-32 flips
         $badCrcGzip = $validGzip;
         $badCrcGzip[strlen($badCrcGzip) - 8] = chr(ord($badCrcGzip[strlen($badCrcGzip) - 8]) ^ 1);
         $badIsizeGzip = $validGzip;
         $badIsizeGzip[strlen($badIsizeGzip) - 4] = chr(ord($badIsizeGzip[strlen($badIsizeGzip) - 4]) ^ 1);
         $badAdlerZlib = $validZlib;
         $badAdlerZlib[strlen($badAdlerZlib) - 1] = chr(ord($badAdlerZlib[strlen($badAdlerZlib) - 1]) ^ 1);

         // Pathological zero-output streams within maxInput: 32 KiB empty deflate blocks, 32 KiB gzip FNAME,
         // interleaved zeros + 32 KiB FNAME, and 16 x 1500 B FNAME members (each < chunkSize=2048, pinning ZLIB_STREAM_END check)
         $emptyBlocks32K = "\x78\x01" . str_repeat("\x00\x00\x00\xff\xff", 6_554) . "\x01\x00\x00\xff\xff\x00\x00\x00\x01";
         $fnameFlood32K = "\x1f\x8b\x08\x08\x00\x00\x00\x00\x00\x03" . str_repeat('a', 32_768) . "\x00\x03\x00\x00\x00\x00\x00\x00\x00\x00\x00";
         $interleavedFlood = (string) gzencode(str_repeat("\0", 65_536)) . $fnameFlood32K;
         $smallFnameMember = "\x1f\x8b\x08\x08\x00\x00\x00\x00\x00\x03" . str_repeat('b', 1_500) . "\x00\x03\x00\x00\x00\x00\x00\x00\x00\x00\x00";
         $fnameMembers16 = str_repeat($smallFnameMember, 16);
         // Kills zero-clamp removal on ZLIB_STREAM_END branch: 64 KiB zeros followed by 15 single-chunk FNAME members
         $zerosThenSmallFnameMembers15 = (string) gzencode(str_repeat("\0", 65_536)) . str_repeat($smallFnameMember, 15);

         $called400 = 0;
         $nextGuard400 = static function (object $Request, object $Response) use (&$called400): object {
            $called400++;

            return $Response(code: 200);
         };

         $cases400 = [
            'post-empty-gzip' => [$Default, 'POST', 'gzip', ''],
            'get-empty-deflate' => [$Default, 'GET', 'deflate', ''],
            'head-nonempty-corrupt-gzip' => [$Default, 'HEAD', 'gzip', 'not-a-gzip-stream'],
            'corrupt-gzip' => [$Default, 'POST', 'gzip', 'not-a-gzip-stream'],
            'corrupt-deflate' => [$Default, 'POST', 'deflate', 'not-a-zlib-stream'],
            'truncated-gzip-1b' => [$Default, 'POST', 'gzip', substr($validGzip, 0, -1)],
            'truncated-gzip-4b' => [$Default, 'POST', 'gzip', substr($validGzip, 0, -4)],
            'truncated-deflate-1b' => [$Default, 'POST', 'deflate', substr($validZlib, 0, -1)],
            'truncated-deflate-4b' => [$Default, 'POST', 'deflate', substr($validZlib, 0, -4)],
            'bad-crc32-gzip' => [$Default, 'POST', 'gzip', $badCrcGzip],
            'bad-isize-gzip' => [$Default, 'POST', 'gzip', $badIsizeGzip],
            'bad-adler32-deflate' => [$Default, 'POST', 'deflate', $badAdlerZlib],
            'raw-rfc1951-under-deflate' => [$Default, 'POST', 'deflate', (string) gzdeflate('raw-deflate-bypass')],
            'trailing-junk-gzip' => [$Default, 'POST', 'gzip', $validGzip . 'junk'],
            'trailing-junk-deflate' => [$Default, 'POST', 'deflate', $validZlib . "\x00"],
            'concat-deflate' => [$Default, 'POST', 'deflate', $validZlib . $validZlib],
            'gzip-members-17' => [$Default, 'POST', 'gzip', $members17],
            'inner-empty-layer' => [$Layered3, 'POST', 'deflate, gzip', (string) gzencode('')],
            'empty-blocks-32k' => [$Default, 'POST', 'deflate', $emptyBlocks32K],
            'fname-flood-32k' => [$Default, 'POST', 'gzip', $fnameFlood32K],
            'interleaved-zeros-then-fname-32k' => [$Default, 'POST', 'gzip', $interleavedFlood],
            'fname-16x1500b-members' => [$Default, 'POST', 'gzip', $fnameMembers16],
            'zeros-then-15x1500b-fname-members' => [$Default, 'POST', 'gzip', $zerosThenSmallFnameMembers15],
         ];
         $failed400 = [];
         foreach ($cases400 as $label => [$Middleware, $method, $encoding, $payload]) {
            $Request = $makeRequest(
               method: $method,
               headers: [['Content-Encoding', $encoding]],
               body: $payload
            );
            $Response = new Response;
            $Middleware->process($Request, $Response, $nextGuard400);
            if ($Response->code !== 400 || $Response->Body->raw !== 'Bad Request') {
               $failed400[$label] = [$Response->code, $Response->Body->raw];
            }
         }

         // Verify PCNTL async signals preserved AND outer caller error handler still installed
         $asyncStillTrue = $previousAsync === null || pcntl_async_signals() === true;
         $decompressionWarnings = $warnings;
         trigger_error('probe-handler-alive', E_USER_WARNING);
         $handlerSurvived = count($warnings) === 1 && ($warnings[0][1] ?? '') === 'probe-handler-alive';

         yield new Assertion(
            description: 'Invalid/corrupt/truncated/flipped-trailer/raw-RFC1951/trailing/17-member/empty-block/FNAME/non-empty-HEAD streams return 400 with zero warnings, preserving PCNTL async signals and outer error handler',
            fallback: json_encode([
               'failed' => $failed400,
               'called' => $called400,
               'decompressionWarnings' => $decompressionWarnings,
               'asyncStillTrue' => $asyncStillTrue,
               'handlerSurvived' => $handlerSurvived,
            ])
         )
            ->expect(
               $failed400 === []
               && $called400 === 0
               && $decompressionWarnings === []
               && $asyncStillTrue
               && $handlerSurvived
            )
            ->to->be(true)
            ->assert();

         // @ 413 Content Too Large — maxSize boundary (exact pass vs +1 fail) and maxInput O(1) guard
         $Bound = new Decompression(maxSize: 1024);
         $exact1024 = str_repeat('A', 1024);
         $over1025 = str_repeat('A', 1025);

         $PassGzip = new Response;
         $Bound->process(
            $makeRequest(method: 'POST', headers: [['Content-Encoding', 'gzip']], body: (string) gzencode($exact1024)),
            $PassGzip,
            static fn ($Req, $Res): object => $Res(code: 200)
         );
         $PassDeflate = new Response;
         $Bound->process(
            $makeRequest(method: 'POST', headers: [['Content-Encoding', 'deflate']], body: (string) gzcompress($exact1024)),
            $PassDeflate,
            static fn ($Req, $Res): object => $Res(code: 200)
         );

         $called413 = 0;
         $nextGuard413 = static function (object $Request, object $Response) use (&$called413): object {
            $called413++;

            return $Response(code: 200);
         };
         $FailGzip = new Response;
         $Bound->process(
            $makeRequest(method: 'POST', headers: [['Content-Encoding', 'gzip']], body: (string) gzencode($over1025)),
            $FailGzip,
            $nextGuard413
         );
         $FailDeflate = new Response;
         $Bound->process(
            $makeRequest(method: 'POST', headers: [['Content-Encoding', 'deflate']], body: (string) gzcompress($over1025)),
            $FailDeflate,
            $nextGuard413
         );
         // Oversized compressed stream producing 0 bytes (> maxInput on maxSize: 16_384) -> O(1) 413
         $Tight16K = new Decompression(maxSize: 16_384);
         $OversizedInputResponse = new Response;
         $Tight16K->process(
            $makeRequest(method: 'POST', headers: [['Content-Encoding', 'deflate']], body: $emptyBlocks32K),
            $OversizedInputResponse,
            $nextGuard413
         );
         // Non-empty HEAD carrying a bomb must still be refused with 413
         $HeadBombResponse = new Response;
         $Bound->process(
            $makeRequest(method: 'HEAD', headers: [['Content-Encoding', 'gzip']], body: (string) gzencode($over1025)),
            $HeadBombResponse,
            $nextGuard413
         );
         // maxSize: 0 rejects 1-byte decoded payload
         $ZeroMaxFail = new Response;
         (new Decompression(maxSize: 0))->process(
            $makeRequest(method: 'POST', headers: [['Content-Encoding', 'gzip']], body: (string) gzencode('x')),
            $ZeroMaxFail,
            $nextGuard413
         );

         yield new Assertion(
            description: 'maxSize boundary, O(1) maxInput ceiling, non-empty HEAD bomb, and maxSize: 0 enforce 413 Content Too Large',
            fallback: json_encode([
               'passGzip' => $PassGzip->code,
               'passDeflate' => $PassDeflate->code,
               'failGzip' => [$FailGzip->code, $FailGzip->Body->raw],
               'failDeflate' => [$FailDeflate->code, $FailDeflate->Body->raw],
               'oversizedInput' => $OversizedInputResponse->code,
               'headBomb' => $HeadBombResponse->code,
               'zeroMax' => $ZeroMaxFail->code,
               'called' => $called413,
            ])
         )
            ->expect(
               $PassGzip->code === 200
               && $PassDeflate->code === 200
               && $FailGzip->code === 413
               && $FailGzip->Body->raw === 'Content Too Large'
               && $FailDeflate->code === 413
               && $FailDeflate->Body->raw === 'Content Too Large'
               && $OversizedInputResponse->code === 413
               && $HeadBombResponse->code === 413
               && $ZeroMaxFail->code === 413
               && $called413 === 0
            )
            ->to->be(true)
            ->assert();

         // @ 64 MiB gzip & RFC 1950 deflate bombs abort incrementally with bounded peak RAM (< 8 MiB delta — kills single-shot gzdecode/zlib_decode mutants)
         $bomb64M_gzip = $buildBomb(ZLIB_ENCODING_GZIP, 67_108_864);
         $bomb64M_zlib = $buildBomb(ZLIB_ENCODING_DEFLATE, 67_108_864);

         memory_reset_peak_usage();
         $beforeGzip = memory_get_usage(false);
         $DefaultBombGzip = new Response;
         $Default->process(
            $makeRequest(method: 'POST', headers: [['Content-Encoding', 'gzip']], body: $bomb64M_gzip),
            $DefaultBombGzip,
            $nextGuard413
         );
         $deltaGzip = memory_get_peak_usage(false) - $beforeGzip;

         memory_reset_peak_usage();
         $beforeZlib = memory_get_usage(false);
         $DefaultBombZlib = new Response;
         $Default->process(
            $makeRequest(method: 'POST', headers: [['Content-Encoding', 'deflate']], body: $bomb64M_zlib),
            $DefaultBombZlib,
            $nextGuard413
         );
         $deltaZlib = memory_get_peak_usage(false) - $beforeZlib;

         yield new Assertion(
            description: '64 MiB gzip and RFC 1950 deflate bombs abort with 413 and < 8 MiB peak memory delta (proving incremental inflation)',
            fallback: json_encode([
               'gzip' => [$DefaultBombGzip->code, $deltaGzip],
               'deflate' => [$DefaultBombZlib->code, $deltaZlib],
               'called' => $called413,
            ])
         )
            ->expect(
               $DefaultBombGzip->code === 413
               && $DefaultBombZlib->code === 413
               && $deltaGzip < 8_388_608
               && $deltaZlib < 8_388_608
               && $called413 === 0
            )
            ->to->be(true)
            ->assert();

         // @ Multi-layer intermediate amplification (H1 & R2-M1) refused with 413 even when caller opts into maxLayers: 3
         $innerAmp = "\x78\x01" . str_repeat("\x02\x08\x20\x80\x00", 200_000) . "\x03\x00\x00\x00\x00\x01";
         $wire3Layer = (string) gzencode((string) gzencode($innerAmp, 9), 9);
         $AmpResponse = new Response;
         $Layered3->process(
            $makeRequest(method: 'POST', headers: [['Content-Encoding', 'deflate, gzip, gzip']], body: $wire3Layer),
            $AmpResponse,
            $nextGuard413
         );

         // Compounding probe (R2-M1): ~5.3 KiB wire -> ~15.5 KiB L2 (~3x wire, passes 4x) -> ~46.1 KiB L1
         // (~8.7x wire > 4x originalLength -> 413; whereas 4x currentLength = 62 KiB would pass — kills $currentLength mutant)
         $padRand = '';
         for ($p = 0; $p < 90; $p++) {
            $padRand .= hash('sha512', "r2m1:{$p}", true);
         }
         $seed5K = substr($padRand, 0, 5_120);
         $storedChunk = "\x00" . pack('vv', 5_120, (~5_120) & 0xffff) . $seed5K;
         $midBlock = str_repeat($storedChunk, 3);
         $tailBlock = "\x01\x00\x00\xff\xff" . hash('adler32', str_repeat($seed5K, 9), true);
         $compoundL1Len = 2 + strlen($midBlock) * 3 + strlen($tailBlock);
         $compoundL2 = (string) gzencode("\x78\x01")
            . str_repeat((string) gzencode($midBlock), 3)
            . (string) gzencode($tailBlock);
         $compoundWire = (string) gzencode($compoundL2);
         $CompoundResponse = new Response;
         $Layered3->process(
            $makeRequest(method: 'POST', headers: [['Content-Encoding', 'deflate, gzip, gzip']], body: $compoundWire),
            $CompoundResponse,
            $nextGuard413
         );

         yield new Assertion(
            description: 'Opt-in maxLayers: 3 aborts both 3-layer amplification and wire-relative compounding bombs with 413',
            fallback: json_encode([
               'amp3' => [strlen($wire3Layer), $AmpResponse->code],
               'compound' => [strlen($compoundWire), strlen($compoundL2), $compoundL1Len, $CompoundResponse->code],
               'called' => $called413,
            ])
         )
            ->expect(
               $AmpResponse->code === 413
               && strlen($compoundL2) <= strlen($compoundWire) * 4
               && $compoundL1Len > strlen($compoundWire) * 4
               && $compoundL1Len <= strlen($compoundL2) * 4
               && $CompoundResponse->code === 413
               && $called413 === 0
            )
            ->to->be(true)
            ->assert();

         // @ Opt-in maxRatio guard (single and multi-layer wire expansion budget)
         $repetitive = str_repeat('Z', 16_384);
         $compressedRepetitive = (string) gzencode($repetitive);
         $doubleCompressed = (string) gzencode($compressedRepetitive);
         $TightRatio = new Decompression(maxSize: 65_536, maxRatio: 10, maxLayers: 2);
         $LooseRatio = new Decompression(maxSize: 65_536, maxRatio: 2000, maxLayers: 2);

         $TightSingleResponse = new Response;
         $TightRatio->process(
            $makeRequest(method: 'POST', headers: [['Content-Encoding', 'gzip']], body: $compressedRepetitive),
            $TightSingleResponse,
            $nextGuard413
         );
         $TightDoubleResponse = new Response;
         $TightRatio->process(
            $makeRequest(method: 'POST', headers: [['Content-Encoding', 'gzip, gzip']], body: $doubleCompressed),
            $TightDoubleResponse,
            $nextGuard413
         );
         $LooseSingleResponse = new Response;
         $LooseRatio->process(
            $makeRequest(method: 'POST', headers: [['Content-Encoding', 'gzip']], body: $compressedRepetitive),
            $LooseSingleResponse,
            static fn ($Req, $Res): object => $Res(code: 200)
         );

         // Intermediate-layer maxRatio enforcement (kills dropping $ratioLimit from $intermediateCeiling):
         // 35 B wire -> 320 B intermediate (9.1x > maxRatio: 2) -> 0 B final must abort at outer layer with 413
         $IntermediateRatioGuard = new Decompression(maxSize: 65_536, maxRatio: 2, maxLayers: 2);
         $wire16EmptyInGzip = (string) gzencode(str_repeat((string) gzencode(''), 16), 9);
         $IntermediateRatioResponse = new Response;
         $IntermediateRatioGuard->process(
            $makeRequest(method: 'POST', headers: [['Content-Encoding', 'gzip, gzip']], body: $wire16EmptyInGzip),
            $IntermediateRatioResponse,
            $nextGuard413
         );

         yield new Assertion(
            description: 'Opt-in maxRatio rejects high-expansion payloads across single, layered, and intermediate layers while permitting looser budgets',
            fallback: json_encode([
               'tightSingle' => $TightSingleResponse->code,
               'tightDouble' => $TightDoubleResponse->code,
               'looseSingle' => $LooseSingleResponse->code,
               'intermediateRatio' => [$IntermediateRatioResponse->code, strlen($wire16EmptyInGzip)],
               'called' => $called413,
            ])
         )
            ->expect(
               $TightSingleResponse->code === 413
               && $TightDoubleResponse->code === 413
               && $LooseSingleResponse->code === 200
               && $IntermediateRatioResponse->code === 413
               && $called413 === 0
            )
            ->to->be(true)
            ->assert();

         // @ Post-decompression Request::check() stops gzipped JSON structural memory bombs under maxSize
         $jsonBomb = '[' . str_repeat('[0],', 240_000) . '[0]]';
         $jsonBombGzip = (string) gzencode($jsonBomb);
         $JsonBombRequest = $makeRequest(
            method: 'POST',
            headers: [
               ['Content-Type', 'application/json'],
               ['Content-Encoding', 'gzip'],
               ['Content-Length', (string) strlen($jsonBombGzip)],
            ],
            body: $jsonBombGzip
         );
         $JsonBombResponse = new Response;
         $Default->process($JsonBombRequest, $JsonBombResponse, $nextGuard413);
         yield new Assertion(
            description: 'Gzipped sub-1MiB JSON structural memory bomb fails Request::check(), clears Body, and returns 413',
            fallback: json_encode([
               'code' => $JsonBombResponse->code,
               'bodyLen' => $JsonBombRequest->Body->length,
               'downloaded' => $JsonBombRequest->Body->downloaded,
               'emptyRaw' => $JsonBombRequest->Body->raw === '',
               'called' => $called413,
            ])
         )
            ->expect(
               $JsonBombResponse->code === 413
               && $JsonBombResponse->Body->raw === 'Content Too Large'
               && $JsonBombRequest->Body->raw === ''
               && $JsonBombRequest->Body->length === 0
               && $JsonBombRequest->Body->downloaded === 0
               && $called413 === 0
            )
            ->to->be(true)
            ->assert();
      }
      finally {
         restore_error_handler();
         if ($previousAsync !== null) {
            pcntl_async_signals($previousAsync);
         }
      }
   })
);
