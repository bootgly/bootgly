<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Unit;


use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function array_key_first;
use function assert;
use function chr;
use function count;
use function fclose;
use function is_array;
use function is_resource;
use function ord;
use function pack;
use function str_contains;
use function str_repeat;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function substr;
use function time;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Throwable;

use const Bootgly\WPI;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\HTTP;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Raw\Header;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


return new Test(
   description: 'HTTP static hot-path caches: Header C-scan validation and multi-slot build cache (preset isolation, bounds, secret exclusion), Router literal-prefix catch-all fast path, and Encoder_HTTP2 HPACK cache',
   test: function () {
      // @ 1: Header::validate() / Header::check() C-scan parity (all token & control octets)
      $Header = new Header;
      $validToken = $Header->set('X-Token_09-Test', "ok\tvalue" . chr(0x80));
      $badNameSpace = $Header->set('Bad Name', 'value');
      $badNameEmpty = $Header->set('', 'value');
      $badValNul = $Header->set('X-Nul', "a\x00b");
      $badValDel = $Header->set('X-Del', "a\x7Fb");
      $badValCtrl = $Header->set('X-Ctrl', "a\x01b");

      yield assert(
         assertion: $validToken === true
            && $badNameSpace === false
            && $badNameEmpty === false
            && $badValNul === false
            && $badValDel === false
            && $badValCtrl === false,
         description: 'Header C-scan validate()/check() accepts RFC tokens/HTAB/obs-text and rejects spaces, empty names, NUL, DEL and C0 controls'
      );

      // @ 2: Header::build() multi-slot cache: rotating public headers, empty vs default preset isolation, secret reuse & preset-only marking, and size bounds
      $HeaderBlocksProp = new ReflectionProperty(Header::class, 'cachedBlocks');
      $HeaderSecondProp = new ReflectionProperty(Header::class, 'cachedSecond');
      try {
         $cssRaw = '';
         $cssSensitive = true;
         $jsRaw = '';
         $cssAgain = '';
         $reusedAfterSecretSensitive = true;
         $postHitSecretSensitive = false;
         $postHitSecretHasKey = false;
         $postHitQueuedOk = false;
         $postHitPreparedOk = false;
         $postHitMaskedOk = false;
         $postHitTypeOk = false;
         $postHitPresetOk = false;
         $headerMultiSlotHitVerified = false;
         $headerRolloverCount = 0;
         $customPresetRaw = '';
         $emptyPresetRaw = '';
         $allSecretsMarked = false;
         $queuedSensitive = false;
         $presetSecretSensitive = false;
         $edgeRawLen = 0;
         $preLoopBlockCount = 0;
         $secretOrOversizedLeaked = true;
         $blockCount = 0;

         for ($attempt = 0; $attempt < 3; $attempt++) {
            $secStart = time();
            $HeaderBlocksProp->setValue(null, []);
            $HeaderSecondProp->setValue(null, 0);

            $H1 = new Header;
            $H1->set('Content-Type', 'text/css; charset=UTF-8');
            $H1->set('Cache-Control', 'public, max-age=3600');
            $H1->build();
            $cssRaw = $H1->raw;
            $cssSensitive = $H1->sensitive;

            $H1->clean();
            $H1->set('Content-Type', 'text/javascript; charset=UTF-8');
            $H1->set('Cache-Control', 'public, max-age=3600');
            $H1->set('Content-Encoding', 'br');
            $H1->vary('Accept-Encoding');
            $H1->build();
            $jsRaw = $H1->raw;

            // Reuse the SAME Header across a secret build -> clean() -> cached public CSS hit: $sensitive must reset to false
            $H1->clean();
            $H1->set('X-Api-Key', 'synth-secret-1140-reuse');
            $H1->build();
            $H1->clean();
            $H1->set('Content-Type', 'text/css; charset=UTF-8');
            $H1->set('Cache-Control', 'public, max-age=3600');
            $H1->build();
            $cssAgain = $H1->raw;
            $reusedAfterSecretSensitive = $H1->sensitive;

            // Immediately rebuild the SAME secret on $H1: verifies multi-slot hit synced $builtFields (does not falsely replay CSS!)
            $H1->clean();
            $H1->set('X-Api-Key', 'synth-secret-1140-reuse');
            $H1->build();
            $postHitSecretSensitive = $H1->sensitive;
            $postHitSecretHasKey = str_contains($H1->raw, 'synth-secret-1140-reuse');

            // Verify multi-slot hit also syncs $builtQueued, $builtPrepared, $builtMasked, $builtType and $builtPreset
            $HReuse = new Header;
            $HReuse->build(); // prime default preset-only slot (fields === [])
            $HReuse->clean();
            $HReuse->queue('Set-Cookie', 'sid=synth-secret-1140-qreuse');
            $HReuse->build();
            $HReuse->clean();
            $HReuse->build(); // multi-slot hit (fields === [])
            $HReuse->clean();
            $HReuse->queue('Set-Cookie', 'sid=synth-secret-1140-qreuse');
            $HReuse->build();
            $postHitQueuedOk = $HReuse->sensitive === true && str_contains($HReuse->raw, 'sid=synth-secret-1140-qreuse');

            $HReuse->clean();
            $HReuse->prepare(['X-Prepared' => 'p1']);
            $HReuse->build();
            $HReuse->clean();
            $HReuse->build(); // multi-slot hit
            $HReuse->clean();
            $HReuse->prepare(['X-Prepared' => 'p1']);
            $HReuse->build();
            $postHitPreparedOk = str_contains($HReuse->raw, 'X-Prepared: p1');

            $HReuse->clean();
            $HReuse->remove('Server');
            $HReuse->build();
            $HReuse->clean();
            $HReuse->build(); // multi-slot hit
            $HReuse->clean();
            $HReuse->remove('Server');
            $HReuse->build();
            $postHitMaskedOk = str_contains($HReuse->raw, 'Server:') === false;

            $HReuse->clean();
            $HReuse->type = 'text/plain; charset=UTF-8';
            $HReuse->build(); // prime text/plain slot
            $HReuse->clean();
            $HReuse->build(); // multi-slot hit back to text/html
            $HReuse->clean();
            $HReuse->type = 'text/plain; charset=UTF-8';
            $HReuse->build();
            $postHitTypeOk = str_contains($HReuse->raw, 'Content-Type: text/plain; charset=UTF-8');

            $HReuse->clean();
            $HReuse->preset('X-Preset-Sync', 'yes');
            $HReuse->build();
            $HReuse->clean();
            $HReuse->preset('X-Preset-Sync', null);
            $HReuse->build(); // multi-slot hit on default preset
            $HReuse->clean();
            $HReuse->preset('X-Preset-Sync', 'yes');
            $HReuse->build();
            $postHitPresetOk = str_contains($HReuse->raw, 'X-Preset-Sync: yes');

            // Verify multi-slot cache actually reads from $cachedBlocks (not rebuilding silently)
            $blocksBeforeTag = $HeaderBlocksProp->getValue();
            $cssSlotKey = (string) array_key_first($blocksBeforeTag);
            $originalCssBlock = $blocksBeforeTag[$cssSlotKey];
            $blocksBeforeTag[$cssSlotKey] = "{$originalCssBlock}\r\nX-Cache-Tag: hit";
            $HeaderBlocksProp->setValue(null, $blocksBeforeTag);
            $H1->clean();
            $H1->set('Content-Type', 'text/css; charset=UTF-8');
            $H1->set('Cache-Control', 'public, max-age=3600');
            $H1->build();
            $headerMultiSlotHitVerified = str_contains($H1->raw, 'X-Cache-Tag: hit');
            $blocksBeforeTag[$cssSlotKey] = $originalCssBlock;
            $HeaderBlocksProp->setValue(null, $blocksBeforeTag);

            // Custom preset AND empty preset (Server/Date removed) must never collide with DEFAULT_PRESET
            $H2 = new Header;
            $H2->preset('X-Custom-Preset', 'alpha');
            $H2->set('Content-Type', 'text/css; charset=UTF-8');
            $H2->set('Cache-Control', 'public, max-age=3600');
            $H2->build();
            $customPresetRaw = $H2->raw;

            $HEmptyPreset = new Header;
            $HEmptyPreset->preset('Server', null);
            $HEmptyPreset->preset('Date', null);
            $HEmptyPreset->set('Content-Type', 'text/css; charset=UTF-8');
            $HEmptyPreset->set('Cache-Control', 'public, max-age=3600');
            $HEmptyPreset->build();
            $emptyPresetRaw = $HEmptyPreset->raw;

            // Every HTTP::SECRET_HEADERS field must mark $sensitive = true and never enter static cache
            $allSecretsMarked = true;
            foreach (HTTP::SECRET_HEADERS as $secretName) {
               $HS = new Header;
               $HS->set($secretName, "synth-secret-1140-{$secretName}");
               $HS->build();
               if ($HS->sensitive !== true) {
                  $allSecretsMarked = false;
               }
            }
            // Queued Set-Cookie and preset-only secret must also mark $sensitive = true
            $HQ = new Header;
            $HQ->queue('Set-Cookie', 'sid=synth-secret-1140-cookie');
            $HQ->build();
            $queuedSensitive = $HQ->sensitive;

            $HP = new Header;
            $HP->preset('X-Api-Key', 'synth-secret-1140-preset');
            $HP->build();
            $presetSecretSensitive = $HP->sensitive;

            // Oversized $type (>256B), oversized $cacheKey (>2048B), AND boundary case (cacheKey <= 2048B, raw > 2048B) must skip static cache
            $HBigType = new Header;
            $typePad = str_repeat('a', 300);
            $bigType = "text/plain; x={$typePad}";
            $HBigType->type = $bigType;
            $HBigType->build();

            $HBigRaw = new Header;
            $rawPad = str_repeat('p', 400);
            for ($i = 0; $i < 6; $i++) {
               $HBigRaw->set("X-Pad-{$i}", $rawPad);
            }
            $HBigRaw->build();

            $HEdgeRaw = new Header;
            $edgePad = str_repeat('e', 495);
            for ($i = 0; $i < 4; $i++) {
               $HEdgeRaw->set("X-Edge-{$i}", $edgePad);
            }
            $HEdgeRaw->build();
            $edgeRawLen = strlen($HEdgeRaw->raw);

            $cachedBlocks = $HeaderBlocksProp->getValue();
            $preLoopBlockCount = count($cachedBlocks);
            $secretOrOversizedLeaked = false;
            foreach ($cachedBlocks as $key => $block) {
               $keyStr = (string) $key;
               $blockStr = (string) $block;
               if (
                  str_contains($keyStr, 'synth-secret-1140')
                  || str_contains($blockStr, 'synth-secret-1140')
                  || str_contains($keyStr, $bigType)
                  || str_contains($blockStr, $rawPad)
                  || str_contains($blockStr, $edgePad)
               ) {
                  $secretOrOversizedLeaked = true;
               }
            }

            // Bounded eviction past 64 distinct combinations (exact 64-entry ceiling within one second)
            $H4 = new Header;
            for ($i = 0; $i < 80; $i++) {
               $H4->clean();
               $H4->set('X-Rotate', (string) $i);
               $H4->build();
            }
            $blockCount = count($HeaderBlocksProp->getValue());

            // Deterministic per-second rollover flush pin for Header::$cachedBlocks
            $HeaderSecondProp->setValue(null, time() - 1);
            $H4->clean();
            $H4->set('X-Header-Rollover', 'after-tick');
            $H4->build();
            $headerRolloverCount = count($HeaderBlocksProp->getValue());

            if (time() === $secStart) {
               break;
            }
         }
      }
      finally {
         $HeaderBlocksProp->setValue(null, []);
         $HeaderSecondProp->setValue(null, 0);
      }

      yield assert(
         assertion: $cssAgain === $cssRaw
            && $cssSensitive === false
            && $reusedAfterSecretSensitive === false
            && $postHitSecretSensitive === true
            && $postHitSecretHasKey === true
            && $postHitQueuedOk === true
            && $postHitPreparedOk === true
            && $postHitMaskedOk === true
            && $postHitTypeOk === true
            && $postHitPresetOk === true
            && $headerMultiSlotHitVerified === true
            && $cssRaw !== $jsRaw
            && str_contains($cssAgain, 'Content-Encoding') === false
            && str_contains($jsRaw, 'Content-Encoding: br') === true
            && str_contains($jsRaw, 'Vary: Accept-Encoding') === true
            && str_contains($customPresetRaw, 'X-Custom-Preset: alpha') === true
            && str_contains($cssAgain, 'X-Custom-Preset') === false
            && str_contains($emptyPresetRaw, 'Server:') === false
            && str_contains($emptyPresetRaw, 'Date:') === false
            && str_contains($cssRaw, 'Server: Bootgly') === true
            && $allSecretsMarked === true
            && $queuedSensitive === true
            && $presetSecretSensitive === true
            && $edgeRawLen > 2048
            && $preLoopBlockCount >= 4
            && $secretOrOversizedLeaked === false
            && $blockCount === 64
            && $headerRolloverCount === 1,
         description: 'Header::build() multi-slot cache replays public blocks, syncs $sensitive/$builtFields on reuse, isolates custom/empty presets, excludes secrets/oversized blocks, caps at 64 and flushes on rollover'
      );

      // @ 3: Router literal-prefix catch-all fast path preserves complex classification, skips mid-route inline (.+), and restores WPI globals
      $Router = new Router;
      $handler = static function (Request $Req, Response $Res): Response {
         return $Res;
      };
      $Router->route('/static/:file*', $handler, 'GET');
      $Router->route('/assets/v1/:asset*', $handler, 'GET');
      $Router->route('/multi/:lang/:path*', $handler, 'GET');
      $Router->route('/files/:name(.+)/download', $handler, 'GET');
      $Router->route('/:fallback*', $handler, 'GET');

      $RouterRef = new ReflectionClass(Router::class);
      $RouterRef->getMethod('flatten')->invoke($Router);
      $RouterRef->getProperty('cached')->setValue($Router, true);

      $prefixes = [];
      foreach ($RouterRef->getProperty('dynamicCache')->getValue($Router) as $bySeg) {
         foreach ($bySeg as $entries) {
            foreach ($entries as $entry) {
               $prefixes[$entry['pattern']] = [$entry['type'], $entry['prefix'], $entry['prefixLength']];
            }
         }
      }

      $WPI = WPI;
      $OldRequest = isSet($WPI->Request) ? $WPI->Request : null;
      $OldResponse = isSet($WPI->Response) ? $WPI->Response : null;
      try {
         $Req = new Request;
         $Req->method = 'GET';
         $Req->protocol = 'HTTP/1.1';
         $URIProp = new ReflectionProperty(Request::class, 'URI');
         $URLProp = new ReflectionProperty(Request::class, '_URL');
         $WPI->Request = $Req;
         $WPI->Response = new Response;

         $resolve = static function (string $URI) use ($Router, $Req, $URIProp, $URLProp): array {
            $URIProp->setValue($Req, $URI);
            $URLProp->setValue($Req, null);
            $Matched = $Router->resolve();
            $params = [];
            foreach ($Router->Route->Params as $k => $v) {
               $params[$k] = $v;
            }
            return [$Matched !== null, $params];
         };

         [$mStatic, $pStatic] = $resolve('/static/js/app.js');
         [$mDeep, $pDeep] = $resolve('/assets/v1/img/hero.webp');
         [$mBare, $pBare] = $resolve('/static/');
         [$mNewline, $pNewline] = $resolve("/static/bad\nline");
         [$mMulti, $pMulti] = $resolve('/multi/en/docs/intro.md');
         [$mInline, $pInline] = $resolve('/files/docs/report.pdf/download');
         [$mInlineLiteral, $pInlineLiteral] = $resolve('/files/:name(.+)/not-download');
         [$mRootFallback, $pRootFallback] = $resolve('/about/team');
      }
      finally {
         if ($OldRequest !== null) {
            $WPI->Request = $OldRequest;
         }
         else {
            unset($WPI->Request);
         }
         if ($OldResponse !== null) {
            $WPI->Response = $OldResponse;
         }
         else {
            unset($WPI->Response);
         }
      }

      yield assert(
         assertion: $prefixes['/^\/static\/(.+)$/D'] === ['complex', '/static/', 8]
            && $prefixes['/^\/assets\/v1\/(.+)$/D'] === ['complex', '/assets/v1/', 11]
            && $prefixes['/^\/(.+)$/D'] === ['complex', '/', 1]
            && $prefixes['/^\/multi\/([^\/]+)\/(.+)$/D'] === ['complex', null, 0]
            && $prefixes['/^\/files\/(.+)\/download$/D'] === ['complex', null, 0]
            && $mStatic === true && $pStatic === ['file' => 'js/app.js']
            && $mDeep === true && $pDeep === ['asset' => 'img/hero.webp']
            && $mBare === true && $pBare === ['fallback' => 'static']
            && $mNewline === false
            && $mMulti === true && $pMulti === ['lang' => 'en', 'path' => 'docs/intro.md']
            && $mInline === true && $pInline === ['name' => 'docs/report.pdf']
            && $mInlineLiteral === true && $pInlineLiteral === ['fallback' => 'files/:name(.+)/not-download']
            && $mRootFallback === true && $pRootFallback === ['fallback' => 'about/team'],
         description: 'Router literal-prefix catch-all routes resolve via fast path while leaving multi-param and mid-route inline (.+) routes on PCRE'
      );

      // @ 4: Encoder_HTTP2::frame() rotating multi-slot HPACK cache, per-second rollover flush, bounded eviction (128), and secret exclusion
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $BlocksProp = new ReflectionProperty(Encoder_HTTP2::class, 'cachedBlocks');
      $SecondProp = new ReflectionProperty(Encoder_HTTP2::class, 'cachedSecond');
      $SingleCodeProp = new ReflectionProperty(Encoder_HTTP2::class, 'cachedCode');
      $SingleHeaderProp = new ReflectionProperty(Encoder_HTTP2::class, 'cachedHeader');
      $SingleSizeProp = new ReflectionProperty(Encoder_HTTP2::class, 'cachedSize');
      $SingleBlockProp = new ReflectionProperty(Encoder_HTTP2::class, 'cachedBlock');
      $resetEncoderCache = static function () use (
         $BlocksProp,
         $SecondProp,
         $SingleCodeProp,
         $SingleHeaderProp,
         $SingleSizeProp,
         $SingleBlockProp
      ): void {
         $BlocksProp->setValue(null, []);
         $SecondProp->setValue(null, 0);
         $SingleCodeProp->setValue(null, 0);
         $SingleHeaderProp->setValue(null, '');
         $SingleSizeProp->setValue(null, null);
         $SingleBlockProp->setValue(null, '');
      };

      $Sockets = [];
      $Connection = null;
      try {
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$context = [];
         if ($OldEvent === null) {
            $Connections = (new ReflectionClass(Connections::class))->newInstanceWithoutConstructor();
            TCP_Server_CLI::$Event = new Select($Connections);
         }

         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not open socket pair for Encoder_HTTP2 cache test.');
         }
         [$Server, $Client] = $Pair;
         $Sockets = $Pair;
         stream_set_blocking($Server, false);
         stream_set_blocking($Client, false);

         $Connection = new Connection($Server, '127.0.0.1', 40140);
         $Decoder = new Decoder_HTTP2;
         $Connection->decoded = $Decoder;
         // ! Feed real wire SETTINGS_HEADER_TABLE_SIZE=0 so this test exercises the static context-free HPACK block cache
         $zeroWire = HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', 1, 0));
         $Decoder->decode($Connection, $zeroWire, strlen($zeroWire));
         $Decoder->outbox = '';
         $zeroPrefix = $Decoder->prepend();
         if ($zeroPrefix !== "\x20") {
            throw new RuntimeException('Expected \\x20 Dynamic Table Size Update after wire SETTINGS_HEADER_TABLE_SIZE=0.');
         }

         $afterRotateCount = 0;
         $css1Block = '';
         $css2Block = '';
         $wireCss1 = '';
         $wireJs = '';
         $wireApiKey = '';
         $wireCookie = '';
         $wireAuth = '';
         $wireHasApiKey = false;
         $h2SecretCached = true;
         $h2OversizedCached = true;
         $h2MultiSlotHitVerified = false;
         $h2BlocksFinal = [];
         $rolloverCount = 0;
         $streamSeq = 1;

         $frameOne = static function (array $headers, string $body, null|string $queuedCookie = null) use ($Connection, $Decoder, &$streamSeq): string {
            $streamId = $streamSeq;
            $streamSeq += 2;
            $Decoder->window = 1 << 20;
            $Stream = new Stream(
               $streamId,
               $Decoder->Remote->window,
               $Decoder->Local->window,
               $Decoder->Bodies
            );
            $Decoder->Streams[$streamId] = $Stream;
            $Decoder->opened++;

            $Req = new Request;
            $Req->method = 'GET';
            $Req->stream = $streamId;

            $Res = new Response;
            $Res->reset($Connection, $Req);
            foreach ($headers as $k => $v) {
               $Res->Header->set($k, $v);
            }
            if ($queuedCookie !== null) {
               $Res->Header->queue('Set-Cookie', $queuedCookie);
            }
            $Res->send($body);

            $len = null;
            return Encoder_HTTP2::frame($Res, 200, $Req, [], $Connection, $len);
         };

         for ($attempt = 0; $attempt < 3; $attempt++) {
            $secStart = time();
            $resetEncoderCache();
            $HeaderBlocksProp->setValue(null, []);
            $HeaderSecondProp->setValue(null, 0);

            // Rotate CSS -> JS -> CSS and confirm both blocks populate cachedBlocks and replay cleanly
            $wireCss1 = $frameOne(['Content-Type' => 'text/css; charset=UTF-8'], 'body-css');
            $wireJs = $frameOne(['Content-Type' => 'text/javascript; charset=UTF-8', 'Content-Encoding' => 'br'], 'body-js');
            $wireCss2 = $frameOne(['Content-Type' => 'text/css; charset=UTF-8'], 'body-css');
            $afterRotateCount = count($BlocksProp->getValue());

            // Verify multi-slot cache READ vs re-encode: replay CSS with a tagged block in $cachedBlocks (single-slot cleared)
            $h2Map = $BlocksProp->getValue();
            $h2CssKey = (string) array_key_first($h2Map);
            $origH2Block = $h2Map[$h2CssKey];
            $taggedH2Block = "{$origH2Block}\x00";
            $h2Map[$h2CssKey] = $taggedH2Block;
            $BlocksProp->setValue(null, $h2Map);
            $SingleBlockProp->setValue(null, '');
            $wireCssTagged = $frameOne(['Content-Type' => 'text/css; charset=UTF-8'], 'body-css');
            $taggedLen = (ord($wireCssTagged[0]) << 16) | (ord($wireCssTagged[1]) << 8) | ord($wireCssTagged[2]);
            $h2MultiSlotHitVerified = substr($wireCssTagged, 9, $taggedLen) === $taggedH2Block;
            $h2Map[$h2CssKey] = $origH2Block;
            $BlocksProp->setValue(null, $h2Map);
            $SingleBlockProp->setValue(null, '');

            // Oversized public headers (> 2048B) must never enter Encoder_HTTP2 single-slot or multi-slot caches
            $h2Pad = str_repeat('h', 450);
            $h2LargeHeaders = [];
            for ($i = 0; $i < 5; $i++) {
               $h2LargeHeaders["X-H2-Pad-{$i}"] = $h2Pad;
            }
            $frameOne($h2LargeHeaders, 'big');
            $h2OversizedCached = str_contains((string) $SingleHeaderProp->getValue(), $h2Pad);
            foreach ($BlocksProp->getValue() as $key => $block) {
               if (str_contains((string) $key, $h2Pad) || str_contains((string) $block, $h2Pad)) {
                  $h2OversizedCached = true;
               }
            }

            // Secret headers (X-Api-Key, Authorization, queued Set-Cookie) must emit on wire yet NEVER enter cachedBlocks or single-slot cache
            $wireApiKey = $frameOne(['X-Api-Key' => 'synth-h2-apikey-1140'], 'secret-1');
            $wireCookie = $frameOne(['Content-Type' => 'text/plain'], 'secret-2', 'sid=synth-h2-cookie-1140');
            $wireAuth = $frameOne(['Authorization' => 'Bearer synth-h2-auth-1140'], 'secret-3');

            $h2SingleHeader = (string) $SingleHeaderProp->getValue();
            $h2SingleBlock = (string) $SingleBlockProp->getValue();
            $h2BlocksAfterSecrets = $BlocksProp->getValue();
            $h2SecretCached = str_contains($h2SingleHeader, 'synth-h2-') || str_contains($h2SingleBlock, 'synth-h2-');
            foreach ($h2BlocksAfterSecrets as $key => $block) {
               if (str_contains((string) $key, 'synth-h2-') || str_contains((string) $block, 'synth-h2-')) {
                  $h2SecretCached = true;
               }
            }

            $css1Len = (ord($wireCss1[0]) << 16) | (ord($wireCss1[1]) << 8) | ord($wireCss1[2]);
            $css2Len = (ord($wireCss2[0]) << 16) | (ord($wireCss2[1]) << 8) | ord($wireCss2[2]);
            $css1Block = substr($wireCss1, 9, $css1Len);
            $css2Block = substr($wireCss2, 9, $css2Len);

            $apiPayloadLen = (ord($wireApiKey[0]) << 16) | (ord($wireApiKey[1]) << 8) | ord($wireApiKey[2]);
            $decodedApi = (new HPACK)->decode(substr($wireApiKey, 9, $apiPayloadLen), 16_384) ?? [];
            $wireHasApiKey = false;
            foreach ($decodedApi as [$hk, $hv]) {
               if ($hk === 'x-api-key' && $hv === 'synth-h2-apikey-1140') {
                  $wireHasApiKey = true;
               }
            }

            // Eviction past 128 distinct public combinations within one wall second
            for ($i = 0; $i < 140; $i++) {
               $frameOne(['X-H2-Rotate' => (string) $i], 'x');
            }
            $h2BlocksFinal = $BlocksProp->getValue();

            // Deterministic per-second rollover flush pin: force cachedSecond to previous second and emit 1 new block -> count drops from 128 to 1
            $SecondProp->setValue(null, time() - 1);
            $frameOne(['X-H2-Rollover' => 'after-tick'], 'r');
            $rolloverCount = count($BlocksProp->getValue());

            if (time() === $secStart) {
               break;
            }
         }

         yield assert(
            assertion: $afterRotateCount === 2
               && $css1Block === $css2Block
               && $h2MultiSlotHitVerified === true
               && $wireCss1 !== $wireJs
               && $wireApiKey !== '' && $wireCookie !== '' && $wireAuth !== ''
               && $wireHasApiKey === true
               && $h2SecretCached === false
               && $h2OversizedCached === false
               && is_array($h2BlocksFinal) === true
               && count($h2BlocksFinal) === 128
               && $rolloverCount === 1,
            description: 'Encoder_HTTP2::frame() caches and replays rotating public HPACK blocks up to 128 entries, flushes on rollover, and excludes secrets and >2048B headers'
         );

         // @ 5: Header::$type NUL collision guard and Response\Raw::$sharedWire secret/size exclusion
         $HeaderBlocksProp->setValue(null, []);
         $HeaderSecondProp->setValue(null, 0);
         $RouteA = new Header;
         $RouteA->type = 'text/plain';
         $RouteA->set('X-Role', 'admin');
         $RouteA->build();

         $RouteB = new Header;
         $RouteB->type = "text/plain\x00X-Role\x01admin";
         $RouteB->build();
         $nulCollisionInjected = str_contains($RouteB->raw, 'X-Role: admin');

         $SharedWire = new ReflectionProperty(Response::class, 'sharedWire');
         $SharedStatus = new ReflectionProperty(Response::class, 'sharedWireStatus');
         $SharedHeader = new ReflectionProperty(Response::class, 'sharedWireHeader');
         $SharedBody = new ReflectionProperty(Response::class, 'sharedWireBody');
         $OldSW = [
            $SharedWire->getValue(),
            $SharedStatus->getValue(),
            $SharedHeader->getValue(),
            $SharedBody->getValue(),
         ];
         try {
            $populatedShared = false;
            $hitShared = false;
            $secretExcluded = false;
            $oversizeExcluded = false;
            $Req11 = new Request;
            $Req11->protocol = 'HTTP/1.1';
            $Req11->method = 'GET';
            $ReqProp = new ReflectionProperty(Response::class, 'Request');

            for ($attempt = 0; $attempt < 3; $attempt++) {
               $secStart = time();
               $SharedWire->setValue(null, '');
               $SharedStatus->setValue(null, '');
               $SharedHeader->setValue(null, '');
               $SharedBody->setValue(null, '');

               $R1 = new Response(code: 200, body: 'ok-shared');
               $ReqProp->setValue($R1, $Req11);
               $R1->Header->type = 'text/plain; charset=UTF-8';
               $R1->Header->build();
               $len1 = 0;
               $wire1 = $R1->encode($Connection, $len1);
               $populatedShared = $SharedWire->getValue() === $wire1 && $SharedBody->getValue() === 'ok-shared';

               // Prove the read fast-path actually returns $sharedWire (not a fresh rebuild)
               $SharedWire->setValue(null, 'SENTINEL-SHARED-WIRE');
               $R2 = new Response(code: 200, body: 'ok-shared');
               $ReqProp->setValue($R2, $Req11);
               $R2->Header->type = 'text/plain; charset=UTF-8';
               $R2->Header->build();
               $len2 = 0;
               $wire2 = $R2->encode($Connection, $len2);
               $hitShared = $wire2 === 'SENTINEL-SHARED-WIRE';

               // Secret response must neither hit nor overwrite sharedWire (read + write guards on fresh Responses)
               $RSecretRead = new Response(code: 200, body: 'secret-body');
               $ReqProp->setValue($RSecretRead, $Req11);
               $RSecretRead->Header->set('X-Api-Key', 'synth-raw-secret-1140');
               $RSecretRead->Header->build();
               $SharedWire->setValue(null, 'SENTINEL-SECRET-READ');
               $SharedHeader->setValue(null, $RSecretRead->Header->raw);
               $SharedBody->setValue(null, 'secret-body');
               $lenS = 0;
               $wireS = $RSecretRead->encode($Connection, $lenS);
               $secretReadBlocked = $wireS !== 'SENTINEL-SECRET-READ'
                  && $SharedWire->getValue() === 'SENTINEL-SECRET-READ';

               // Fresh Response (empty $this->wire) proving write-side secret exclusion
               $SharedWire->setValue(null, $wire1);
               $SharedHeader->setValue(null, $R1->Header->raw);
               $SharedBody->setValue(null, 'ok-shared');
               $RSecretWrite = new Response(code: 200, body: 'secret-body');
               $ReqProp->setValue($RSecretWrite, $Req11);
               $RSecretWrite->Header->set('X-Api-Key', 'synth-raw-secret-1140');
               $RSecretWrite->Header->build();
               $lenS2 = 0;
               $wireS2 = $RSecretWrite->encode($Connection, $lenS2);
               $secretExcluded = $secretReadBlocked
                  && str_contains($wireS2, 'synth-raw-secret-1140')
                  && str_contains((string) $SharedWire->getValue(), 'synth-raw-secret-1140') === false
                  && $SharedBody->getValue() === 'ok-shared';

               // Body > 256 bytes must not replace sharedWire
               $RBig = new Response(code: 200, body: str_repeat('B', 257));
               $ReqProp->setValue($RBig, $Req11);
               $RBig->Header->type = 'text/plain; charset=UTF-8';
               $RBig->Header->build();
               $lenB = 0;
               $RBig->encode($Connection, $lenB);
               $oversizeExcluded = $SharedBody->getValue() === 'ok-shared';

               if (time() === $secStart) {
                  break;
               }
            }
         }
         finally {
            $SharedWire->setValue(null, $OldSW[0]);
            $SharedStatus->setValue(null, $OldSW[1]);
            $SharedHeader->setValue(null, $OldSW[2]);
            $SharedBody->setValue(null, $OldSW[3]);
         }

         yield assert(
            assertion: $nulCollisionInjected === false
               && $populatedShared === true
               && $hitShared === true
               && $secretExcluded === true
               && $oversizeExcluded === true,
            description: 'Header::build() blocks NUL cache-key collisions and Response::encode() static sharedWire caches small public wires while excluding secrets and >256B bodies'
         );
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
         $resetEncoderCache();
         $HeaderBlocksProp->setValue(null, []);
         $HeaderSecondProp->setValue(null, 0);
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
      }
   }
);
