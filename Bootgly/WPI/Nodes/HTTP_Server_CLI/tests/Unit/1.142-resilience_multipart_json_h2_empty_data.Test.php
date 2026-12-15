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
use function array_shift;
use function count;
use function fclose;
use function file_get_contents;
use function fopen;
use function fread;
use function fwrite;
use function gc_collect_cycles;
use function hrtime;
use function ini_get;
use function ini_set;
use function intdiv;
use function is_array;
use function is_int;
use function is_resource;
use function is_string;
use function json_encode;
use function max;
use function memory_get_peak_usage;
use function memory_get_usage;
use function memory_reset_peak_usage;
use function microtime;
use function mkdir;
use function ord;
use function rmdir;
use function str_contains;
use function str_repeat;
use function str_split;
use function str_starts_with;
use function stream_set_blocking;
use function stream_set_chunk_size;
use function stream_set_read_buffer;
use function stream_socket_pair;
use function stream_wrapper_register;
use function stream_wrapper_unregister;
use function strlen;
use function strpos;
use function substr;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function unpack;
use Closure;
use Generator;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Throwable;

use const Bootgly\WPI;
use Bootgly\ABI\Data\Language;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Encoder as ServerEncoder;
use Bootgly\WPI\Endpoints\Servers\Packages as ServerPackages;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Holding;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Streaming;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Exchange;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * H-HSC-35, H-HSC-36, H-HSC-38 — Parser & HTTP/2 resilience regressions:
 * (A) `Decoder_Downloading` zero-copy offset cursor, exact `$maxMultipartHeaderSize`
 *     splits (`\r\n\r` + `\n`), single-line header fast path, single-slice text-field
 *     caps (`$maxBodySize`, `$maxMultipartFieldSize`, `Bodies` 503, `urlencode()`),
 *     file uploads, 400/413 rejections, and linear 1,050-part flood rejection;
 * (B) `Request::check()` / `input()` / `receive()` `WeakMap` JSON verdict
 *     cache, exact fast-skip cutoff boundary, scope-exit eviction, reused-request
 *     stale-entry 413 eviction (both `$least` and `walk()`), `assume()`/`scrub()`/`reset()`
 *     clearing, cache-miss 1.16 MB unterminated `input()` OOM guard (`< 1 MiB` peak);
 * (C) `Decoder_HTTP2` CVE-2019-9518 empty non-`END_STREAM` `DATA` flood cap
 *     (`> 32` → `GOAWAY(ENHANCE_YOUR_CALM)`), `CONTROL_WINDOW` 10 s reset, and
 *     sparing `DATA(END_STREAM)` and non-empty `DATA`.
 */
return new Test(
   description: 'H-HSC-35/36/38: Decoder_Downloading linear cursor & caps, Request JSON cache/OOM guard, and HTTP/2 empty-DATA cap',
   test: new Assertions(Case: function (): Generator {
      $WPI = WPI;
      $OldServer = $WPI->Server ?? null;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldDecoders = TCP_Server_CLI::$Decoders;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldRouter = isSet($WPI->Router) ? $WPI->Router : null;
      $OldAmbientReq = isSet($WPI->Request) ? $WPI->Request : null;
      $OldAmbientRes = isSet($WPI->Response) ? $WPI->Response : null;
      $PoolProp = new ReflectionProperty(Response::class, 'Pool');
      $ContextsProp = new ReflectionProperty(Language::class, 'Contexts');
      $OldPool = $PoolProp->getValue(null);
      $OldContexts = $ContextsProp->getValue(null);
      $oldDeferredTimeout = Response::$deferredTimeout;
      $oldBudget = TCP_Server_CLI::$maxWorkerPendingBytes;
      $oldPendingBytes = TCP_Server_CLI::$pendingBytes;
      $oldBodyBudget = Bodies::$maxWorkerBodySize;
      $oldMaxFields = Request::$maxMultipartFields;
      $oldMaxHeader = Request::$maxMultipartHeaderSize;
      $oldMaxFieldSize = Request::$maxMultipartFieldSize;
      $oldMaxBody = Request::$maxBodySize;

      $savedConnStatics = [];
      $connProps = [
         'Connections', 'Supervised', 'Sweeper', 'sweep', 'Lingering',
         'SlowLingering', 'Carrying', 'Writing', 'Draining', 'drainingMeta',
         'pressured', 'memoryPressured', 'drainingPressured', 'drainingEvictions',
         'lastDrainProbeNS', 'overflowTimer', 'overflowToken', 'OverflowLoop',
         'overloaded', 'overloadSeconds', 'lastOverloadNS',
         'stats', 'reads', 'read', 'received',
      ];
      foreach ($connProps as $prop) {
         $Ref = new ReflectionProperty(Connections::class, $prop);
         $savedConnStatics[$prop] = $Ref->getValue(null);
      }

      $ValidatedProp = new ReflectionProperty(Request::class, 'ValidatedJson');
      $oldValidatedJson = $ValidatedProp->getValue(null);

      $MakePackage = static function (): Packages {
         return new class extends Packages {
            public string $rejectedRaw = '';
            public function __construct () {}
            public function reject (string $raw): void
            {
               $this->rejected = true;
               $this->rejectedRaw = $raw;
            }
         };
      };

      $RunMultipartChunks = static function (
         string $boundary,
         array $chunks
      ) use ($MakePackage): array {
         $total = 0;
         foreach ($chunks as $c) {
            $total += strlen($c);
         }
         $Request = new Request;
         $Request->reset();
         $Request->Body->length = $total;
         $Request->Body->waiting = true;

         $Decoder = new Decoder_Downloading;
         $Decoder->init($boundary);
         $Decoder->Request = $Request;
         $Package = $MakePackage();
         $Package->Decoder = $Decoder;

         $State = States::Incomplete;
         foreach ($chunks as $chunk) {
            $State = $Decoder->decode($Package, $chunk, strlen($chunk));
            if ($State !== States::Incomplete) {
               break;
            }
         }

         return [$State, $Request, $Package];
      };

      $RunMultipart = static function (
         string $boundary,
         string $payload,
         int $chunkSize = 0
      ) use ($RunMultipartChunks): array {
         $chunks = $chunkSize > 0 ? str_split($payload, $chunkSize) : [$payload];

         return $RunMultipartChunks($boundary, $chunks);
      };

      $dlDir = sys_get_temp_dir() . '/bootgly-res35-' . uniqid('', true);
      $dlCounter = "{$dlDir}/counter";
      @mkdir($dlDir, 0700, true);
      $ReqFile = null;
      $ServerEvent = null;
      $HoldEncoder = null;
      $followScheme = '';
      $CleanupConns = [];
      $CleanupSocks = [];

      try {
         $Server = new HTTP_Server_CLI;
         $ServerEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
         $WPI->Server = $Server;
         TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
         Bodies::$maxWorkerBodySize = 64 * 1024 * 1024;
         Buffers::reset();
         Downloads::init(path: $dlCounter);

         // @@ A1) Decoder_Downloading: plain names, bracket/encoded names (incl. `&` and `=`), empty values, epilogue
         $b = '----BootglyRes35';
         $body = "--{$b}\r\n"
            . "Content-Disposition: form-data; name=\"plain_1.a-b\"\r\n\r\n"
            . "hello world\r\n"
            . "--{$b}\r\n"
            . "Content-Disposition: form-data; name=\"empty\"\r\n\r\n"
            . "\r\n"
            . "--{$b}\r\n"
            . "Content-Disposition: form-data; name=\"items[0]\"\r\n\r\n"
            . "alpha\r\n"
            . "--{$b}\r\n"
            . "Content-Disposition: form-data; name=\"items[1]\"\r\n\r\n"
            . "beta\r\n"
            . "--{$b}\r\n"
            . "Content-Disposition: form-data; name=\"has space\"\r\n\r\n"
            . "spaced\r\n"
            . "--{$b}\r\n"
            . "Content-Disposition: form-data; name=\"a&b=c\"\r\n\r\n"
            . "escaped\r\n"
            . "--{$b}--\r\n"
            . "ignored epilogue text";

         [$StateSingle, $ReqSingle] = $RunMultipart("--{$b}", $body, 0);
         [$StateChunk3, $ReqChunk3] = $RunMultipart("--{$b}", $body, 3);
         [$StateChunk7, $ReqChunk7] = $RunMultipart("--{$b}", $body, 7);

         $expectedFields = [
            'plain_1_a-b' => 'hello world',
            'empty' => '',
            'items' => ['alpha', 'beta'],
            'has_space' => 'spaced',
            'a&b=c' => 'escaped',
         ];

         yield new Assertion(
            description: 'H-HSC-35: offset-cursor Decoder_Downloading matches across single-chunk, 3-byte, and 7-byte splits (including `&`/`=` urlencode escaping and epilogue)',
            fallback: 'States/fields: ' . json_encode([
               $StateSingle->name,
               $StateChunk3->name,
               $StateChunk7->name,
               $ReqSingle->fields,
               $ReqChunk3->fields,
            ])
         )
            ->expect([
               $StateSingle === States::Complete,
               $StateChunk3 === States::Complete,
               $StateChunk7 === States::Complete,
               $ReqSingle->fields,
               $ReqChunk3->fields,
               $ReqChunk7->fields,
            ])
            ->to->be([true, true, true, $expectedFields, $expectedFields, $expectedFields])
            ->assert();

         // @@ A2) Decoder_Downloading: file upload + text field interleaved (both orders: field->file and file->field exercising $filesContainers > 0), then clean() in finally
         $fileBody = "--{$b}\r\n"
            . "Content-Disposition: form-data; name=\"title\"\r\n\r\n"
            . "report\r\n"
            . "--{$b}\r\n"
            . "Content-Disposition: form-data; name=\"doc\"; filename=\"sample.txt\"\r\n"
            . "Content-Type: text/plain\r\n\r\n"
            . "file-bytes-0123456789\r\n"
            . "--{$b}\r\n"
            . "Content-Disposition: form-data; name=\"after\"\r\n\r\n"
            . "tail\r\n"
            . "--{$b}--\r\n";

         [$StateFile, $ReqFile] = $RunMultipart("--{$b}", $fileBody, 11);
         [$StateFileOne, $ReqFileOne] = $RunMultipart("--{$b}", $fileBody, 0);
         // SEC-R8-1 / TP-R8-1: chunk boundary immediately after non-fast part header `\r\n\r\n` MUST NOT drop $headersRaw!
         [$StateFileSplit, $ReqFileSplit] = $RunMultipartChunks("--{$b}", [
            "--{$b}\r\nContent-Disposition: form-data; name=\"doc\"; filename=\"sample.txt\"\r\nContent-Type: text/plain\r\n\r\n",
            "file-bytes-0123456789\r\n--{$b}--\r\n",
         ]);
         [$StateMultiHdrSplit, $ReqMultiHdrSplit] = $RunMultipartChunks("--{$b}", [
            "--{$b}\r\nContent-Disposition: form-data; name=\"comment\"\r\nContent-Type: text/plain\r\n\r\n",
            "Content-Disposition: form-data; name=\"admin\"\r\n\r\n1\r\n--{$b}--\r\n",
         ]);
         [$StateBadHdrSplit, , $PkgBadHdrSplit] = $RunMultipartChunks("--{$b}", [
            "--{$b}\r\nContent-Disposition: form-data; name=\"\"\r\n\r\n",
            "Content-Disposition: form-data; name=\"smuggled\"\r\n\r\nevil\r\n--{$b}--\r\n",
         ]);
         $uploaded = $ReqFile->files['doc'] ?? null;
         $fileContent = (is_array($uploaded) && is_string($uploaded['tmp_name'] ?? null) && $uploaded['tmp_name'] !== '')
            ? (string) @file_get_contents($uploaded['tmp_name'])
            : '';
         $uploadedSplit = $ReqFileSplit->files['doc'] ?? null;
         $fileContentSplit = (is_array($uploadedSplit) && is_string($uploadedSplit['tmp_name'] ?? null) && $uploadedSplit['tmp_name'] !== '')
            ? (string) @file_get_contents($uploadedSplit['tmp_name'])
            : '';
         $ReqFileOne->clean();
         $ReqFileSplit->clean();

         yield new Assertion(
            description: 'H-HSC-35: interleaved text/file upload and chunk-boundary non-fast part headers (file upload, multi-header anti-smuggling, malformed 400) parse cleanly with offset cursor'
         )
            ->expect([
               $StateFile === States::Complete,
               $StateFileOne === States::Complete,
               $StateFileSplit === States::Complete && $fileContentSplit === 'file-bytes-0123456789',
               $StateMultiHdrSplit === States::Complete
                  && $ReqMultiHdrSplit->fields === ['comment' => "Content-Disposition: form-data; name=\"admin\"\r\n\r\n1"],
               $StateBadHdrSplit === States::Rejected && str_starts_with($PkgBadHdrSplit->rejectedRaw, 'HTTP/1.1 400'),
               $ReqFile->fields,
               $ReqFileOne->fields,
               is_array($uploaded) ? ($uploaded['name'] ?? '') : '',
               $fileContent,
            ])
            ->to->be([
               true,
               true,
               true,
               true,
               true,
               ['title' => 'report', 'after' => 'tail'],
               ['title' => 'report', 'after' => 'tail'],
               'sample.txt',
               'file-bytes-0123456789',
            ])
            ->assert();

         // @@ A3) Decoder_Downloading: malformed part headers (400), exact $maxHead splits (200), & oversized header (413)
         $badEmptyName = "--{$b}\r\nContent-Disposition: form-data; name=\"\"\r\n\r\nx\r\n--{$b}--\r\n";
         $badCtlName = "--{$b}\r\nContent-Disposition: form-data; name=\"a\x01b\"\r\n\r\nx\r\n--{$b}--\r\n";
         $badTruncated = "--{$b}\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\nvalue";

         [$StEmpty, , $PkgEmpty] = $RunMultipart("--{$b}", $badEmptyName);
         [$StCtl, , $PkgCtl] = $RunMultipart("--{$b}", $badCtlName);
         [$StTrunc, , $PkgTrunc] = $RunMultipart("--{$b}", $badTruncated);

         Request::$maxMultipartHeaderSize = 64;
         $hdr64 = 'Content-Disposition: form-data; name="' . str_repeat('a', 25) . '"'; // exact 64 bytes
         $hdr65 = 'Content-Disposition: form-data; name="' . str_repeat('a', 26) . '"'; // 65 bytes -> 413
         [$StExactA] = $RunMultipartChunks("--{$b}", ["--{$b}\r\n{$hdr64}", "\r\n\r\nval\r\n--{$b}--\r\n"]);
         [$StExactB] = $RunMultipartChunks("--{$b}", ["--{$b}\r\n{$hdr64}\r\n\r", "\nval\r\n--{$b}--\r\n"]);
         [$StExactC] = $RunMultipartChunks("--{$b}", [
            "--{$b}\r\n" . substr($hdr64, 0, 60),
            substr($hdr64, 60) . "\r\n\r",
            "\nval\r\n--{$b}--\r\n",
         ]);
         [$StOver65, , $PkgOver65] = $RunMultipartChunks("--{$b}", ["--{$b}\r\n{$hdr65}\r\n\r", "\nval\r\n--{$b}--\r\n"]);

         $overHead = "--{$b}\r\nContent-Disposition: form-data; name=\"" . str_repeat('a', 80) . "\"\r\n\r\nx\r\n--{$b}--\r\n";
         [$StOver1, , $PkgOver1] = $RunMultipart("--{$b}", $overHead, 0);
         [$StOverSplit, , $PkgOverSplit] = $RunMultipart("--{$b}", $overHead, 10);
         Request::$maxMultipartHeaderSize = $oldMaxHeader;

         yield new Assertion(
            description: 'H-HSC-35: exact $maxHead splits accept (incl. \\r\\n\\r|\\n); +1 byte, oversized, and malformed headers reject cleanly',
            fallback: json_encode([$StExactA->name, $StExactB->name, $StExactC->name, $StOver65->name])
         )
            ->expect([
               $StEmpty === States::Rejected && str_starts_with($PkgEmpty->rejectedRaw, 'HTTP/1.1 400'),
               $StCtl === States::Rejected && str_starts_with($PkgCtl->rejectedRaw, 'HTTP/1.1 400'),
               $StTrunc === States::Rejected && str_starts_with($PkgTrunc->rejectedRaw, 'HTTP/1.1 400'),
               $StExactA === States::Complete,
               $StExactB === States::Complete,
               $StExactC === States::Complete,
               $StOver65 === States::Rejected && str_starts_with($PkgOver65->rejectedRaw, 'HTTP/1.1 413'),
               $StOver1 === States::Rejected && str_starts_with($PkgOver1->rejectedRaw, 'HTTP/1.1 413'),
               $StOverSplit === States::Rejected && str_starts_with($PkgOverSplit->rejectedRaw, 'HTTP/1.1 413'),
            ])
            ->to->be([true, true, true, true, true, true, true, true, true])
            ->assert();

         // @@ A4) Decoder_Downloading: 1,050-part flood hits 413 cleanly and linearly
         Request::$maxMultipartFields = 1_000;
         $part = "--{$b}\r\nContent-Disposition: form-data; name=\"f\"\r\n\r\nx\r\n";
         $flood = str_repeat($part, 1_050) . "--{$b}--\r\n";
         $t0 = hrtime(true);
         [$StFlood, , $PkgFlood] = $RunMultipart("--{$b}", $flood, 65_536);
         $floodMs = (hrtime(true) - $t0) / 1e6;

         yield new Assertion(
            description: 'H-HSC-35: 1,050-part flood rejects with 413 in linear time (< 500 ms) and releases Bodies ledger',
            fallback: "state={$StFlood->name} raw={$PkgFlood->rejectedRaw} ms={$floodMs} pending=" . TCP_Server_CLI::$pendingBytes
         )
            ->expect([
               $StFlood === States::Rejected,
               str_starts_with($PkgFlood->rejectedRaw, 'HTTP/1.1 413'),
               $floodMs < 500.0,
               TCP_Server_CLI::$pendingBytes === 0,
            ])
            ->to->be([true, true, true, true])
            ->assert();

         // @@ A5) Decoder_Downloading: $singleSlice fast path enforces $maxBodySize (413), $maxMultipartFieldSize (413), and Bodies budget (503)
         Request::$maxBodySize = 8;
         $twoFive = "--{$b}\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\n12345\r\n"
            . "--{$b}\r\nContent-Disposition: form-data; name=\"b\"\r\n\r\n67890\r\n--{$b}--\r\n";
         [$StBodyCap, , $PkgBodyCap] = $RunMultipart("--{$b}", $twoFive, 0);
         Request::$maxBodySize = $oldMaxBody;

         Request::$maxMultipartFieldSize = 4;
         $oneFive = "--{$b}\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\n12345\r\n--{$b}--\r\n";
         [$StFieldCap, , $PkgFieldCap] = $RunMultipart("--{$b}", $oneFive, 0);
         Request::$maxMultipartFieldSize = $oldMaxFieldSize;

         Bodies::$maxWorkerBodySize = 10;
         $plain503Body = "--{$b}\r\nContent-Disposition: form-data; name=\"plain\"\r\n\r\n0123456789abcdef\r\n--{$b}--\r\n";
         $esc503Body = "--{$b}\r\nContent-Disposition: form-data; name=\"k&v=1\"\r\n\r\n0123456789abcdef\r\n--{$b}--\r\n";
         [$St503Plain, , $Pkg503Plain] = $RunMultipart("--{$b}", $plain503Body, 0);
         [$St503Esc, , $Pkg503Esc] = $RunMultipart("--{$b}", $esc503Body, 0);
         // Tight budget below `projected + 65_536` MUST fall back to exact reserve and still complete!
         Bodies::$maxWorkerBodySize = 55_000;
         [$StTightOk, $ReqTightOk] = $RunMultipart("--{$b}", $plain503Body, 0);
         // TP-R8-3: file + completed fast-path field in unfinished chunk under 52_000 B budget MUST 503 (kills $filesContainers = 0)!
         Bodies::$maxWorkerBodySize = 52_000;
         $fileThenFieldChunk = "--{$b}\r\nContent-Disposition: form-data; name=\"doc\"; filename=\"f.txt\"\r\n\r\nxy\r\n"
            . "--{$b}\r\nContent-Disposition: form-data; name=\"after\"\r\n\r\ntail\r\n--{$b}\r\n";
         $ReqFilesCap = new Request;
         $ReqFilesCap->reset();
         $ReqFilesCap->Body->length = strlen($fileThenFieldChunk) + 64;
         $ReqFilesCap->Body->waiting = true;
         $DecFilesCap = new Decoder_Downloading;
         $DecFilesCap->init("--{$b}");
         $DecFilesCap->Request = $ReqFilesCap;
         $PkgFilesCap = $MakePackage();
         $PkgFilesCap->Decoder = $DecFilesCap;
         $StFilesCap = $DecFilesCap->decode($PkgFilesCap, $fileThenFieldChunk, strlen($fileThenFieldChunk));
         $ReqFilesCap->clean();
         Bodies::$maxWorkerBodySize = 64 * 1024 * 1024;
         // TP-R8-3: max_input_nesting_level + 1 brackets on fast-path field MUST reject with 413!
         $maxNestIni = max(1, (int) ini_get('max_input_nesting_level'));
         $deepName = 'a' . str_repeat('[b]', $maxNestIni + 1);
         $deepBody = "--{$b}\r\nContent-Disposition: form-data; name=\"{$deepName}\"\r\n\r\nv\r\n--{$b}--\r\n";
         [$StNestCap, , $PkgNestCap] = $RunMultipart("--{$b}", $deepBody, 0);
         // TP-R8-3 + TP-R9-9: maxMultipartFields > max_input_vars with 1 file part + $maxVarsIni fast-path text fields MUST enforce ($fieldsCount + $filesCount > $maxVars -> 413)!
         $maxVarsIni = max(1, (int) ini_get('max_input_vars'));
         Request::$maxMultipartFields = $maxVarsIni + 10;
         $varsFlood = "--{$b}\r\nContent-Disposition: form-data; name=\"up\"; filename=\"a.txt\"\r\n\r\nx\r\n"
            . str_repeat("--{$b}\r\nContent-Disposition: form-data; name=\"v\"\r\n\r\n1\r\n", $maxVarsIni)
            . "--{$b}--\r\n";
         [$StVarsCap, $ReqVarsCap, $PkgVarsCap] = $RunMultipart("--{$b}", $varsFlood, 65_536);
         $ReqVarsCap->clean();
         Request::$maxMultipartFields = $oldMaxFields;

         // TP-R9-3: tight-budget $heldCap piecewise transitions (7->8, 3_015->3_016, 3_040->3_041, 4_038->4_039) on a 600-field incomplete chunk (exact loop $projected = ~187_840 B vs ~171_584 B if $heldCap were broken/PHP_INT_MAX): MUST 503 at 186_000 B and Incomplete at 189_000 B!
         $hcChunk = '';
         for ($hi = 0; $hi < 600; $hi++) {
            $hcChunk .= "--{$b}\r\nContent-Disposition: form-data; name=\"f{$hi}\"\r\n\r\nv\r\n";
         }
         $hcChunk .= "--{$b}\r\n";
         $runHc = static function (int $budget) use ($b, $hcChunk, $MakePackage): States {
            Bodies::$maxWorkerBodySize = $budget;
            $ReqHc = new Request;
            $ReqHc->reset();
            $ReqHc->Body->length = strlen($hcChunk) + 64;
            $ReqHc->Body->waiting = true;
            $DecHc = new Decoder_Downloading;
            $DecHc->init("--{$b}");
            $DecHc->Request = $ReqHc;
            $PkgHc = $MakePackage();
            $PkgHc->Decoder = $DecHc;
            $StHc = $DecHc->decode($PkgHc, $hcChunk, strlen($hcChunk));
            $DecHc->disconnect();

            return $StHc;
         };
         $hcRej = $runHc(186_000);
         $hcInc = $runHc(189_000);
         $heldCapTightOk = $hcRej === States::Rejected
            && $hcInc === States::Incomplete;
         Bodies::$maxWorkerBodySize = 64 * 1024 * 1024;

         // TP-R9-5: verify all 6 hoisted fast-loop counters flush back onto $Decoder on chunk-boundary exit!
         $ReqFlush = new Request;
         $ReqFlush->reset();
         $flushChunk = "--{$b}\r\nContent-Disposition: form-data; name=\"k1\"\r\n\r\nhello\r\n--{$b}\r\n";
         $ReqFlush->Body->length = strlen($flushChunk) + 64;
         $ReqFlush->Body->waiting = true;
         $DecFlush = new Decoder_Downloading;
         $DecFlush->init("--{$b}");
         $DecFlush->Request = $ReqFlush;
         $PkgFlush = $MakePackage();
         $PkgFlush->Decoder = $DecFlush;
         $StFlush = $DecFlush->decode($PkgFlush, $flushChunk, strlen($flushChunk));
         $flSnap = [
            $StFlush->name,
            (new ReflectionProperty($DecFlush, 'fieldsCount'))->getValue($DecFlush),
            (new ReflectionProperty($DecFlush, 'fieldsSize'))->getValue($DecFlush),
            (new ReflectionProperty($DecFlush, 'fieldsBlocks'))->getValue($DecFlush),
            (new ReflectionProperty($DecFlush, 'nodes'))->getValue($DecFlush),
            (new ReflectionProperty($DecFlush, 'keysBlocks'))->getValue($DecFlush),
         ];
         $hoistedCountersFlushed = $flSnap === ['Incomplete', 1, 5, 64, 1, 64];
         $DecFlush->disconnect();
         // TP-R8-3: DELIMITER_INCOMPLETE handoff inside fused fast loop (chunk ends right after `\r\n--{$b}` and `\r\n--{$b}\r`)!
         [$StDelimSplit1, $ReqDelimSplit1] = $RunMultipartChunks("--{$b}", [
            "--{$b}\r\nContent-Disposition: form-data; name=\"k1\"\r\n\r\nv1\r\n--{$b}",
            "\r\nContent-Disposition: form-data; name=\"k2\"\r\n\r\nv2\r\n--{$b}\r",
            "\nContent-Disposition: form-data; name=\"k3\"\r\n\r\nv3\r\n--{$b}--\r\n",
         ]);
         // Invalid delimiter suffix inside fused fast loop MUST reject with 400 Bad Request
         $badFastDelim = "--{$b}\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\nval\r\n--{$b}INVALID\r\n";
         [$StBadDelim, , $PkgBadDelim] = $RunMultipart("--{$b}", $badFastDelim, 0);
         $ledgerCleanAfter503 = TCP_Server_CLI::$pendingBytes === 0;

         yield new Assertion(
            description: 'H-HSC-35: fused fast path enforces $maxBodySize (413), $maxMultipartFieldSize (413), $maxNesting/$maxVars+$filesCount (413), Bodies budget (503 + tight exact-fallback 200 + $filesContainers + $heldCap), hoisted counter flushes, DELIMITER_INCOMPLETE handoff, and invalid delimiter (400)',
            fallback: json_encode([$hcRej->name, $hcInc->name, $flSnap])
         )
            ->expect([
               $StBodyCap === States::Rejected && str_starts_with($PkgBodyCap->rejectedRaw, 'HTTP/1.1 413'),
               $StFieldCap === States::Rejected && str_starts_with($PkgFieldCap->rejectedRaw, 'HTTP/1.1 413'),
               $St503Plain === States::Rejected && str_starts_with($Pkg503Plain->rejectedRaw, 'HTTP/1.1 503'),
               $St503Esc === States::Rejected && str_starts_with($Pkg503Esc->rejectedRaw, 'HTTP/1.1 503'),
               $StTightOk === States::Complete && $ReqTightOk->fields === ['plain' => '0123456789abcdef'],
               $StFilesCap === States::Rejected && str_starts_with($PkgFilesCap->rejectedRaw, 'HTTP/1.1 503'),
               $StNestCap === States::Rejected && str_starts_with($PkgNestCap->rejectedRaw, 'HTTP/1.1 413'),
               $StVarsCap === States::Rejected && str_starts_with($PkgVarsCap->rejectedRaw, 'HTTP/1.1 413'),
               $heldCapTightOk && $hoistedCountersFlushed,
               $StDelimSplit1 === States::Complete && $ReqDelimSplit1->fields === ['k1' => 'v1', 'k2' => 'v2', 'k3' => 'v3'],
               $StBadDelim === States::Rejected && str_starts_with($PkgBadDelim->rejectedRaw, 'HTTP/1.1 400'),
               $ledgerCleanAfter503,
            ])
            ->to->be([true, true, true, true, true, true, true, true, true, true, true, true])
            ->assert();

         // @@ A6) Packages::follow(): deterministic stream-wrapper tests (zero host AF_UNIX buffer reliance, TP-2/TP-8/CC-7):
         //        Wave-1 413 on 1,050-part multipart-flood, 70 KiB Decoder_Waiting + pipelined GET, non-pipelined 70 KiB POST
         //        (keep-alive + Connection: close + Connections::$stats), 200 KiB 2-read fairness cap, exact 16_383 vs 16_384 B
         //        boundary, and negative guards (timeout, length, pendingBuffer, closeAfterDrain, Decoder_HTTP2 Tier 2d)
         $FollowEncoder = new class implements ServerEncoder {
            public static function encode (ServerPackages $Package, null|int &$length): string
            {
               $Req = HTTP_Server_CLI::$Request;
               if ($Req->Body->waiting) {
                  $length = 0;

                  return '';
               }
               if ($Req->closeConnection) {
                  $Package->closeAfterWrite = true;
               }
               $tag = $Req->method === 'POST'
                  ? 'post:' . strlen($Req->Body->raw)
                  : "get:{$Req->URI}";
               $connHdr = $Req->closeConnection ? "Connection: close\r\n" : '';
               $wire = "HTTP/1.1 200 OK\r\n{$connHdr}Content-Length: " . strlen($tag) . "\r\n\r\n{$tag}";
               $length = strlen($wire);

               return $wire;
            }
         };
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Decoders = [];
         TCP_Server_CLI::$Encoder = $FollowEncoder;
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         HTTP_Server_CLI::$Request = new Request;
         new Connections($Server);

         $DrainSock = static function (mixed $Sock): string {
            $out = '';
            while (is_resource($Sock)) {
               $chunk = @fread($Sock, 65_536);
               if ($chunk === false || $chunk === '') {
                  break;
               }
               $out .= $chunk;
            }

            return $out;
         };

         $followScheme = 'bootglyfollow' . uniqid();
         $FollowStreamClass = new class {
            /** @var array<string, list<string>> */
            public static array $Queues = [];
            /** @var array<string, int> */
            public static array $ReadCalls = [];
            /** @var array<string, string> */
            public static array $Written = [];
            /** @var array<string, bool> */
            public static array $BlockWrites = [];
            /** @var array<string, null|Closure> */
            public static array $OnRead = [];
            /** @var array<string, bool> */
            public static array $EofOnEmpty = [];
            /** @var null|resource */
            public mixed $context = null;
            private string $tag = '';
            public function stream_open (string $path, string $mode, int $options, null|string &$openedPath): bool
            {
               $this->tag = $path;
               self::$ReadCalls[$path] = 0;
               self::$Written[$path] = '';

               return isSet(self::$Queues[$path]);
            }
            public function stream_read (int $count): string
            {
               $call = ++self::$ReadCalls[$this->tag];
               $Hook = self::$OnRead[$this->tag] ?? null;
               if ($Hook !== null) {
                  $res = $Hook($call, $count);
                  if (is_string($res)) {
                     return $res;
                  }
               }
               if (self::$Queues[$this->tag] === []) {
                  return '';
               }
               $chunk = self::$Queues[$this->tag][0];
               if (strlen($chunk) <= $count) {
                  array_shift(self::$Queues[$this->tag]);

                  return $chunk;
               }
               self::$Queues[$this->tag][0] = substr($chunk, $count);

               return substr($chunk, 0, $count);
            }
            public function stream_write (string $data): int
            {
               if (self::$BlockWrites[$this->tag] ?? false) {
                  return 0;
               }
               self::$Written[$this->tag] .= $data;

               return strlen($data);
            }
            public function stream_eof (): bool
            {
               if (self::$EofOnEmpty[$this->tag] ?? false) {
                  return self::$Queues[$this->tag] === [];
               }

               return false;
            }
            public function stream_set_option (int $option, int $arg1, int $arg2): bool
            {
               return true;
            }
         };
         stream_wrapper_register($followScheme, $FollowStreamClass::class);
         $OpenMem = static function (string $name, array $chunks, int $port) use ($followScheme, $FollowStreamClass, &$CleanupConns, &$CleanupSocks): array {
            $URI = "{$followScheme}://{$name}";
            $FollowStreamClass::$Queues[$URI] = $chunks;
            $Sock = fopen($URI, 'r+');
            stream_set_chunk_size($Sock, 65_536);
            $CleanupSocks[] = $Sock;
            $Conn = new Connection($Sock, '127.0.0.1', $port, secure: false);
            $CleanupConns[] = $Conn;

            return [$Conn, $Sock, $URI];
         };

         $ReadCountProp = new ReflectionProperty(Packages::class, 'readCount');
         $ReadBytesProp = new ReflectionProperty(Packages::class, 'readBytes');
         $ReclaimableProp = new ReflectionProperty(Packages::class, 'ReclaimableDecoder');
         $PendingBufProp = new ReflectionProperty(Packages::class, 'pendingBuffer');

         // A6.1: 1,050-part multipart-flood (~76 KiB) rejects with 413 on ONE reading() call!
         Request::$maxMultipartFields = 1_000;
         $mpFloodBody = str_repeat("--{$b}\r\nContent-Disposition: form-data; name=\"f\"\r\n\r\nx\r\n", 1_050) . "--{$b}--\r\n";
         $mpFloodReq = "POST /upload HTTP/1.1\r\nHost: localhost\r\nContent-Type: multipart/form-data; boundary={$b}\r\nContent-Length: " . strlen($mpFloodBody) . "\r\n\r\n{$mpFloodBody}";
         [$ConnA61, $SockA61, $uriA61] = $OpenMem('a61', [$mpFloodReq], 41421);
         $ConnA61->reading($SockA61);
         $wireA61 = $FollowStreamClass::$Written[$uriA61];
         $a61Diag = [
            $ReadCountProp->getValue($ConnA61),
            $FollowStreamClass::$ReadCalls[$uriA61],
            $ConnA61->rejected,
            $ConnA61->Decoder === null,
            $ReclaimableProp->getValue($ConnA61) === null,
            substr($wireA61, 0, 24),
            TCP_Server_CLI::$pendingBytes,
         ];
         $a61Ok = $ReadCountProp->getValue($ConnA61) === 2
            && $FollowStreamClass::$ReadCalls[$uriA61] === 2
            && $ConnA61->rejected === true
            && $ConnA61->Decoder === null
            && $ReclaimableProp->getValue($ConnA61) === null
            && str_starts_with($wireA61, 'HTTP/1.1 413')
            && TCP_Server_CLI::$pendingBytes === 0;
         $ConnA61->close();

         // A6.2: 70 KiB JSON Decoder_Waiting + pipelined GET /ping both answer in order on ONE reading() call!
         $json70 = '{"s":"' . str_repeat('a', 69_992) . '"}';
         $pipe70 = "POST /json HTTP/1.1\r\nHost: localhost\r\nContent-Type: application/json\r\nContent-Length: " . strlen($json70) . "\r\n\r\n{$json70}"
            . "GET /ping HTTP/1.1\r\nHost: localhost\r\n\r\n";
         [$ConnA62, $SockA62, $uriA62] = $OpenMem('a62', [$pipe70], 41422);
         $ConnA62->reading($SockA62);
         $wireA62 = $FollowStreamClass::$Written[$uriA62];
         $a62Ok = $ReadCountProp->getValue($ConnA62) === 2
            && $ConnA62->Decoder === null
            && $ReclaimableProp->getValue($ConnA62) === null
            && $ConnA62->carry === ''
            && str_contains($wireA62, 'post:70000')
            && str_contains($wireA62, 'get:/ping')
            && strpos($wireA62, 'post:70000') < strpos($wireA62, 'get:/ping')
            && str_starts_with($wireA62, 'HTTP/1.1 200 OK');
         $ConnA62->close();

         // A6.3: Non-pipelined 70 KiB POST (keep-alive + Connection: close + Connections::$stats = true)
         //       Exercises Packages::follow() lines 883-887 & 910-931 directly (TP-2)!
         Connections::$stats = true;
         Connections::$reads = 0;
         Connections::$read = 0;
         Connections::$received = 0;
         $single70Keep = "POST /json HTTP/1.1\r\nHost: localhost\r\nContent-Type: application/json\r\nContent-Length: " . strlen($json70) . "\r\n\r\n{$json70}";
         [$ConnA63a, $SockA63a, $uriA63a] = $OpenMem('a63a', [$single70Keep], 41423);
         $ConnA63a->reading($SockA63a);
         $wireA63a = $FollowStreamClass::$Written[$uriA63a];
         $a63KeepOk = $ReadCountProp->getValue($ConnA63a) === 2
            && $ConnA63a->Decoder === null
            && $ConnA63a->lingering === 0
            && str_contains($wireA63a, 'post:70000')
            && Connections::$reads === 2
            && Connections::$read === strlen($single70Keep)
            && Connections::$received === strlen($single70Keep);
         $ConnA63a->close();
         Connections::$stats = false;

         $single70Close = "POST /json HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\nContent-Type: application/json\r\nContent-Length: " . strlen($json70) . "\r\n\r\n{$json70}";
         [$ConnA63b, $SockA63b, $uriA63b] = $OpenMem('a63b', [$single70Close], 41424);
         $ConnA63b->reading($SockA63b);
         $wireA63b = $FollowStreamClass::$Written[$uriA63b];
         $a63CloseOk = $ReadCountProp->getValue($ConnA63b) === 2
            && $ConnA63b->Decoder === null
            && str_contains($wireA63b, 'post:70000')
            && str_contains($wireA63b, 'Connection: close')
            && ($ConnA63b->lingering > 0 || $ConnA63b->status > Connections::STATUS_ESTABLISHED);
         $ConnA63b->close();

         // A6.4: 200 KiB upload stays bounded to 2 reads (131_072 B) on first reading(), then completes cleanly
         $big200 = str_repeat('b', 204_800);
         $req200 = "POST /big HTTP/1.1\r\nHost: localhost\r\nContent-Type: application/octet-stream\r\nContent-Length: 204800\r\n\r\n{$big200}";
         [$ConnA64, $SockA64, $uriA64] = $OpenMem('a64', [$req200], 41425);
         $ConnA64->reading($SockA64);
         $a64Bounded = $ReadCountProp->getValue($ConnA64) === 2 && $ReadBytesProp->getValue($ConnA64) === 131_072;
         for ($step = 0; $step < 6 && $ConnA64->Decoder !== null; $step++) {
            $ConnA64->reading($SockA64);
         }
         $a64Ok = $a64Bounded && $ConnA64->Decoder === null && str_contains($FollowStreamClass::$Written[$uriA64], 'post:204800');
         $ConnA64->close();

         // A6.5: Exact 16_383 vs 16_384 B TLS-record boundary (with 2nd chunk immediately ready in wrapper!) (TP-2)
         $bHdr = "POST /bound HTTP/1.1\r\nHost: localhost\r\nContent-Type: application/octet-stream\r\nContent-Length: 20000\r\n\r\n";
         $bFull = $bHdr . str_repeat('c', 20_000);
         [$ConnB16383, $SockB16383, $uriB16383] = $OpenMem('b16383', [substr($bFull, 0, 16_383), substr($bFull, 16_383)], 41426);
         $ConnB16383->reading($SockB16383);
         $b16383Skipped = $FollowStreamClass::$ReadCalls[$uriB16383] === 1 && $ReadCountProp->getValue($ConnB16383) === 1;
         $ConnB16383->close();

         [$ConnB16384, $SockB16384, $uriB16384] = $OpenMem('b16384', [substr($bFull, 0, 16_384), substr($bFull, 16_384)], 41427);
         $ConnB16384->reading($SockB16384);
         $b16384Followed = $FollowStreamClass::$ReadCalls[$uriB16384] === 2
            && $ReadCountProp->getValue($ConnB16384) === 2
            && str_contains($FollowStreamClass::$Written[$uriB16384], 'post:20000');
         $ConnB16384->close();

         // A6.6: Non-vacuous negative & edge guards — every guard asserts status === STATUS_ESTABLISHED && rejected === false (TP-R12-1, SEC-5, CONC-5)
         $WriteRegProp = new ReflectionProperty(Packages::class, 'writeRegistered');
         $ReclaimIdleProp = new ReflectionProperty(Packages::class, 'reclaimIdle');
         $CloseAfterDrainProp = new ReflectionProperty(Packages::class, 'closeAfterDrain');
         $CarriedProp = new ReflectionProperty(Packages::class, 'carried');

         [$ConnNegT, $SockNegT, $uriNegT] = $OpenMem('negt', [$mpFloodReq], 41428);
         $ConnNegT->reading($SockNegT, timeout: 1);
         $negTimeoutOk = $FollowStreamClass::$ReadCalls[$uriNegT] === 1
            && $ConnNegT->status === Connections::STATUS_ESTABLISHED
            && $ConnNegT->rejected === false;
         $ConnNegT->close();

         [$ConnNegL, $SockNegL, $uriNegL] = $OpenMem('negl', [$mpFloodReq], 41429);
         $ConnNegL->reading($SockNegL, length: 65_536);
         $negLenOk = $FollowStreamClass::$ReadCalls[$uriNegL] === 1
            && $ConnNegL->status === Connections::STATUS_ESTABLISHED
            && $ConnNegL->rejected === false;
         $ConnNegL->close();

         // pendingBuffer !== '' (with writeRegistered=true so defer() preserves pendingBuffer without aborting)
         [$ConnNegP, $SockNegP, $uriNegP] = $OpenMem('negp', [$mpFloodReq], 41430);
         $FollowStreamClass::$BlockWrites[$uriNegP] = true;
         $WriteRegProp->setValue($ConnNegP, true);
         $PendingBufProp->setValue($ConnNegP, 'queued-bytes');
         $ConnNegP->reading($SockNegP);
         $negPendingOk = $FollowStreamClass::$ReadCalls[$uriNegP] === 1
            && $ConnNegP->status === Connections::STATUS_ESTABLISHED
            && $ConnNegP->rejected === false
            && $ConnNegP->Decoder instanceof Decoder_Downloading
            && $PendingBufProp->getValue($ConnNegP) === 'queued-bytes';
         $FollowStreamClass::$BlockWrites[$uriNegP] = false;
         $PendingBufProp->setValue($ConnNegP, '');
         $ConnNegP->close();

         // Decoder_HTTP2 (Resuming) installed from Decoder_ ($hadDecoder === false) on valid >= 16_384 B h2c prior-knowledge
         $HpackA6 = new HPACK;
         $h2HdrA6 = $HpackA6->encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':authority', 'localhost'],
            [':path', '/upload'],
         ]);
         $h2ValidChunk = HTTP2::PREFACE
            . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, $h2HdrA6)
            . Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('h', 8_192))
            . Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('h', 8_192));
         [$ConnNegH2, $SockNegH2, $uriNegH2] = $OpenMem('negh2', [$h2ValidChunk, Frame::pack(HTTP2::FRAME_PING, 0, 0, '12345678')], 41431);
         $ConnNegH2->reading($SockNegH2);
         $negH2Ok = $FollowStreamClass::$ReadCalls[$uriNegH2] === 1
            && $ConnNegH2->status === Connections::STATUS_ESTABLISHED
            && $ConnNegH2->rejected === false
            && $ConnNegH2->Decoder instanceof Decoder_HTTP2
            && $ReclaimableProp->getValue($ConnNegH2) === $ConnNegH2->Decoder
            && $ReclaimIdleProp->getValue($ConnNegH2) === false;
         if ($ConnNegH2->Decoder instanceof Decoder_HTTP2) {
            $ConnNegH2->Decoder->disconnect();
         }
         $ConnNegH2->close();

         // $hadDecoder === true: pre-installed non-Resuming stateful decoder skips follow()
         $HadSubDec = new class($ReclaimableProp, $ReclaimIdleProp) implements Decoder {
            private ReflectionProperty $ReclaimableProp;
            private ReflectionProperty $ReclaimIdleProp;
            public function __construct (ReflectionProperty $ReclaimableProp, ReflectionProperty $ReclaimIdleProp)
            {
               $this->ReclaimableProp = $ReclaimableProp;
               $this->ReclaimIdleProp = $ReclaimIdleProp;
            }
            public function decode (ServerPackages $Package, string $buffer, int $size): States
            {
               $Package->Decoder = $this;
               $this->ReclaimableProp->setValue($Package, $this);
               $this->ReclaimIdleProp->setValue($Package, false);

               return States::Complete;
            }
         };
         [$ConnNegHad, $SockNegHad, $uriNegHad] = $OpenMem('neghad', [str_repeat('a', 17_000), str_repeat('b', 1_000)], 41432);
         $ConnNegHad->Decoder = $HadSubDec;
         $ConnNegHad->reading($SockNegHad);
         $negHadDecoderOk = $FollowStreamClass::$ReadCalls[$uriNegHad] === 1
            && $ConnNegHad->status === Connections::STATUS_ESTABLISHED
            && $ConnNegHad->rejected === false
            && $ConnNegHad->Decoder === $HadSubDec;
         $ConnNegHad->close();

         // reclaimIdle === true, carry !== '', Decoder !== ReclaimableDecoder, and closeAfterDrain === true (set during decode()) each skip follow()
         $OrigFollowDecoder = TCP_Server_CLI::$Decoder;
         $negMode = '';
         $SubGuardDecA = new class implements Decoder {
            public function decode (ServerPackages $Package, string $buffer, int $size): States
            {
               return States::Complete;
            }
         };
         $SubGuardDecB = new class implements Decoder {
            public function decode (ServerPackages $Package, string $buffer, int $size): States
            {
               return States::Complete;
            }
         };
         $CarryProp = new ReflectionProperty(Packages::class, 'carry');
         $GuardDispatchDec = new class($negMode, $SubGuardDecA, $SubGuardDecB, $ReclaimableProp, $ReclaimIdleProp, $CarryProp, $CloseAfterDrainProp) implements Decoder {
            private string $mode;
            private Decoder $SubA;
            private Decoder $SubB;
            private ReflectionProperty $ReclaimableProp;
            private ReflectionProperty $ReclaimIdleProp;
            private ReflectionProperty $CarryProp;
            private ReflectionProperty $CloseAfterDrainProp;
            public function __construct (string &$mode, Decoder $SubA, Decoder $SubB, ReflectionProperty $ReclaimableProp, ReflectionProperty $ReclaimIdleProp, ReflectionProperty $CarryProp, ReflectionProperty $CloseAfterDrainProp)
            {
               $this->mode = &$mode;
               $this->SubA = $SubA;
               $this->SubB = $SubB;
               $this->ReclaimableProp = $ReclaimableProp;
               $this->ReclaimIdleProp = $ReclaimIdleProp;
               $this->CarryProp = $CarryProp;
               $this->CloseAfterDrainProp = $CloseAfterDrainProp;
            }
            public function decode (ServerPackages $Package, string $buffer, int $size): States
            {
               HTTP_Server_CLI::$Request->Body->waiting = true;
               $Package->Decoder = $this->SubA;
               if ($this->mode === 'idle') {
                  $this->ReclaimableProp->setValue($Package, $this->SubA);
                  $this->ReclaimIdleProp->setValue($Package, true);
               }
               else if ($this->mode === 'carry') {
                  $this->ReclaimableProp->setValue($Package, $this->SubA);
                  $this->ReclaimIdleProp->setValue($Package, false);
                  $this->CarryProp->setValue($Package, 'leftover');
               }
               else if ($this->mode === 'mismatch') {
                  $this->ReclaimableProp->setValue($Package, $this->SubB);
                  $this->ReclaimIdleProp->setValue($Package, false);
               }
               else if ($this->mode === 'closeAfterDrain') {
                  $this->ReclaimableProp->setValue($Package, $this->SubA);
                  $this->ReclaimIdleProp->setValue($Package, false);
                  $this->CloseAfterDrainProp->setValue($Package, true);
               }

               return States::Complete;
            }
         };
         TCP_Server_CLI::$Decoder = $GuardDispatchDec;
         try {
            // closeAfterDrain === true directly isolates Packages::follow() line 876 (since reading() discards/lingers closeAfterDrain before follow())
            $FollowRef = new ReflectionMethod(Packages::class, 'follow');
            [$ConnNegCad, $SockNegCad, $uriNegCad] = $OpenMem('negcad', [str_repeat('x', 1_000)], 41433);
            $ConnNegCad->Decoder = $SubGuardDecA;
            $ReclaimableProp->setValue($ConnNegCad, $SubGuardDecA);
            $ReclaimIdleProp->setValue($ConnNegCad, false);
            $CloseAfterDrainProp->setValue($ConnNegCad, true);
            $FollowRef->invokeArgs($ConnNegCad, [&$SockNegCad]);
            $cadSkipped = $FollowStreamClass::$ReadCalls[$uriNegCad] === 0
               && $ConnNegCad->status === Connections::STATUS_ESTABLISHED
               && $ConnNegCad->rejected === false
               && $ConnNegCad->closeAfterDrain === true;
            // Positive control on same connection: clearing closeAfterDrain allows follow() to read!
            $CloseAfterDrainProp->setValue($ConnNegCad, false);
            $FollowRef->invokeArgs($ConnNegCad, [&$SockNegCad]);
            $negCloseAfterDrainOk = $cadSkipped && $FollowStreamClass::$ReadCalls[$uriNegCad] === 1;
            $ConnNegCad->close();

            $negMode = 'idle';
            [$ConnNegIdle, $SockNegIdle, $uriNegIdle] = $OpenMem('negidle', [str_repeat('i', 17_000), str_repeat('j', 1_000)], 41434);
            $ConnNegIdle->reading($SockNegIdle);
            $negIdleOk = $FollowStreamClass::$ReadCalls[$uriNegIdle] === 1
               && $ConnNegIdle->status === Connections::STATUS_ESTABLISHED
               && $ConnNegIdle->rejected === false;
            $ConnNegIdle->close();

            $negMode = 'carry';
            [$ConnNegCarry, $SockNegCarry, $uriNegCarry] = $OpenMem('negcarry', [str_repeat('c', 17_000), str_repeat('d', 1_000)], 41435);
            $ConnNegCarry->reading($SockNegCarry);
            $negCarryOk = $FollowStreamClass::$ReadCalls[$uriNegCarry] === 1
               && $ConnNegCarry->status === Connections::STATUS_ESTABLISHED
               && $ConnNegCarry->rejected === false;
            $ConnNegCarry->close();

            $negMode = 'mismatch';
            [$ConnNegMis, $SockNegMis, $uriNegMis] = $OpenMem('negmis', [str_repeat('m', 17_000), str_repeat('n', 1_000)], 41436);
            $ConnNegMis->reading($SockNegMis);
            $negMismatchOk = $FollowStreamClass::$ReadCalls[$uriNegMis] === 1
               && $ConnNegMis->status === Connections::STATUS_ESTABLISHED
               && $ConnNegMis->rejected === false;
            $ConnNegMis->close();
         }
         finally {
            HTTP_Server_CLI::$Request->Body->waiting = false;
            TCP_Server_CLI::$Decoder = $OrigFollowDecoder;
         }

         // $this->carried = false reset inside follow(): split head in $carry -> >= 16_384 B body -> follow() + pipelined GET
         $splitHead1 = "POST /json HTTP/1.1\r\nHost: loc";
         $splitHead2 = "alhost\r\nContent-Type: application/json\r\nContent-Length: " . strlen($json70) . "\r\n\r\n" . substr($json70, 0, 20_000);
         $splitTail3 = substr($json70, 20_000) . "GET /ping HTTP/1.1\r\nHost: localhost\r\n\r\n";
         [$ConnCar, $SockCar, $uriCar] = $OpenMem('carreset', [$splitHead1, $splitHead2, $splitTail3], 41437);
         $ConnCar->reading($SockCar);
         $carAfterHead1 = $ConnCar->carry === $splitHead1;
         $ConnCar->reading($SockCar);
         $wireCar = $FollowStreamClass::$Written[$uriCar];
         $carriedResetOk = $carAfterHead1
            && $FollowStreamClass::$ReadCalls[$uriCar] === 3
            && $CarriedProp->getValue($ConnCar) === false
            && str_contains($wireCar, 'post:70000')
            && str_contains($wireCar, 'get:/ping')
            && strpos($wireCar, 'post:70000') < strpos($wireCar, 'get:/ping');
         $ConnCar->close();

         // @fread throwing inside follow() is caught cleanly without uncaught exception
         [$ConnThrowF, $SockThrowF, $uriThrowF] = $OpenMem('throwf', [substr($bFull, 0, 16_384), substr($bFull, 16_384)], 41438);
         $FollowStreamClass::$OnRead[$uriThrowF] = static function (int $call): null|string {
            if ($call === 2) {
               throw new RuntimeException('FREAD_FOLLOW_THROW');
            }

            return null;
         };
         $followThrowCaught = false;
         try {
            $ConnThrowF->reading($SockThrowF);
         }
         catch (Throwable) {
            $followThrowCaught = true;
         }
         $followThrowOk = $followThrowCaught === false
            && $FollowStreamClass::$ReadCalls[$uriThrowF] === 2
            && $ConnThrowF->status === Connections::STATUS_ESTABLISHED;
         unset($FollowStreamClass::$OnRead[$uriThrowF]);
         $ConnThrowF->close();

         // SEC-5 + SEC-R13-1: follow() draining empty read with feof() === true closes dead connection when largeWrite === false,
         //                    but defers to reading() linger()/spare() when largeWrite === true
         $eofHdr = "POST /upload HTTP/1.1\r\nHost: localhost\r\nContent-Type: application/octet-stream\r\nContent-Length: 100000\r\n\r\n";
         $eofChunk1 = $eofHdr . str_repeat('z', 16_384 - strlen($eofHdr));
         [$ConnEofF, $SockEofF, $uriEofF] = $OpenMem('eoff', [$eofChunk1], 41439);
         $FollowStreamClass::$EofOnEmpty[$uriEofF] = true;
         $ConnEofF->reading($SockEofF);
         $followEofPlainOk = $FollowStreamClass::$ReadCalls[$uriEofF] === 2
            && $ConnEofF->status === Connections::STATUS_CLOSED
            && $ConnEofF->Decoder === null
            && TCP_Server_CLI::$pendingBytes === 0;
         unset($FollowStreamClass::$EofOnEmpty[$uriEofF]);
         $ConnEofF->close();

         [$ConnEofLw, $SockEofLw, $uriEofLw] = $OpenMem('eoflw', [$eofChunk1], 41442);
         $LargeWriteProp = new ReflectionProperty(Packages::class, 'largeWrite');
         $LargeWriteProp->setValue($ConnEofLw, true);
         $FollowStreamClass::$EofOnEmpty[$uriEofLw] = true;
         $ConnEofLw->reading($SockEofLw);
         $followEofOk = $followEofPlainOk
            && $FollowStreamClass::$ReadCalls[$uriEofLw] === 2
            && $ConnEofLw->status === Connections::STATUS_ESTABLISHED
            && $ConnEofLw->Decoder !== null;
         unset($FollowStreamClass::$EofOnEmpty[$uriEofLw]);
         $ConnEofLw->close();

         // CONC-5: re-entrant stream_read() clearing Decoder OR closing status while returning non-empty bytes in follow()
         //         (avoid calling fclose() on the actively-reading userland stream inside stream_read(), which triggers a PHP 8.4 streams.c NULL-readbuf SIGSEGV)
         [$ConnReentF, $SockReentF, $uriReentF] = $OpenMem('reentf', [substr($bFull, 0, 16_384)], 41440);
         $FollowStreamClass::$OnRead[$uriReentF] = static function (int $call) use ($ConnReentF): null|string {
            if ($call === 2) {
               $ConnReentF->Decoder = null;

               return 'late-bytes-after-clear';
            }

            return null;
         };
         $reentCrash = false;
         try {
            $ConnReentF->reading($SockReentF);
         }
         catch (Throwable) {
            $reentCrash = true;
         }
         $reentNullOk = $reentCrash === false
            && $FollowStreamClass::$ReadCalls[$uriReentF] === 2
            && $ConnReentF->Decoder === null;
         unset($FollowStreamClass::$OnRead[$uriReentF]);
         $ConnReentF->close();

         $StatusProp = new ReflectionProperty(Connection::class, 'status');
         $bRest = substr($bFull, 16_384);
         [$ConnReentS, $SockReentS, $uriReentS] = $OpenMem('reents', [substr($bFull, 0, 16_384)], 41441);
         $FollowStreamClass::$OnRead[$uriReentS] = static function (int $call) use ($ConnReentS, $StatusProp, $bRest): null|string {
            if ($call === 2) {
               $StatusProp->setValue($ConnReentS, Connections::STATUS_CLOSED);

               return $bRest;
            }

            return null;
         };
         $reentStatusCrash = false;
         try {
            $ConnReentS->reading($SockReentS);
         }
         catch (Throwable) {
            $reentStatusCrash = true;
         }
         $followReentOk = $reentNullOk
            && $reentStatusCrash === false
            && $FollowStreamClass::$ReadCalls[$uriReentS] === 2
            && $ConnReentS->status === Connections::STATUS_CLOSED
            && $ConnReentS->Decoder !== null
            && ($FollowStreamClass::$Written[$uriReentS] ?? '') === '';
         unset($FollowStreamClass::$OnRead[$uriReentS]);
         $StatusProp->setValue($ConnReentS, Connections::STATUS_ESTABLISHED);
         $ConnReentS->close();

         $negGuardsOk = $negTimeoutOk
            && $negLenOk
            && $negPendingOk
            && $negH2Ok
            && $negHadDecoderOk
            && $negCloseAfterDrainOk
            && $negIdleOk
            && $negCarryOk
            && $negMismatchOk
            && $carriedResetOk
            && $followThrowOk
            && $followEofOk
            && $followReentOk;

         yield new Assertion(
            description: 'H-HSC-35: Packages::follow() rejects 1,050-part multipart-flood on Wave 1, settles pipelined/non-pipelined 70 KiB POSTs (keep-alive, close, stats), bounds 200 KiB to 2 reads, honors 16_383/16_384 B boundary, and enforces all non-vacuous negative/EOF/re-entrancy guards',
            fallback: json_encode([$a61Ok, $a61Diag, $a62Ok, $a63KeepOk, $a63CloseOk, $a64Ok, $b16383Skipped, $b16384Followed, $negTimeoutOk, $negLenOk, $negPendingOk, $negH2Ok, $negHadDecoderOk, $negCloseAfterDrainOk, $negIdleOk, $negCarryOk, $negMismatchOk, $carriedResetOk, $followThrowOk, $followEofOk, $followReentOk])
         )
            ->expect([
               $a61Ok,
               $a62Ok,
               $a63KeepOk && $a63CloseOk,
               $a64Ok,
               $b16383Skipped && $b16384Followed,
               $negGuardsOk,
            ])
            ->to->be([true, true, true, true, true, true])
            ->assert();

         // @@ A7) Decoder_Downloading::collect() consecutive-name cache (plain + bracket/encoded + 1-byte/empty/multi-byte values),
         //        same-length plain->non-plain invalidation ($prevPlainLen = -1), 16B & 80B plain cache bins,
         //        direct ReflectionMethod mid-chunk 413 no-flush proof, and tight-budget Bodies accounting for repeated names (TP-5, TP-R12-3)
         $cacheBody = "--{$b}\r\nContent-Disposition: form-data; name=\"f\"\r\n\r\n1\r\n"
            . "--{$b}\r\nContent-Disposition: form-data; name=\"f\"\r\n\r\n\r\n"
            . "--{$b}\r\nContent-Disposition: form-data; name=\"f\"\r\n\r\nz\r\n"
            . "--{$b}\r\nContent-Disposition: form-data; name=\"g\"\r\n\r\nhello-world\r\n"
            . "--{$b}\r\nContent-Disposition: form-data; name=\"g\"\r\n\r\n2\r\n"
            . "--{$b}\r\nContent-Disposition: form-data; name=\"f\"\r\n\r\nfinal\r\n"
            . "--{$b}\r\nContent-Disposition: form-data; name=\"abcd\"\r\n\r\np4\r\n"
            . "--{$b}\r\nContent-Disposition: form-data; name=\"a[b]\"\r\n\r\nv1\r\n"
            . "--{$b}\r\nContent-Disposition: form-data; name=\"a[b]\"\r\n\r\nv2\r\n"
            . "--{$b}\r\nContent-Disposition: form-data; name=\"abcde\"\r\n\r\np5\r\n"
            . "--{$b}\r\nContent-Disposition: form-data; name=\"x&y=1\"\r\n\r\ne1\r\n"
            . "--{$b}\r\nContent-Disposition: form-data; name=\"x&y=1\"\r\n\r\ne2\r\n"
            . "--{$b}\r\nContent-Disposition: form-data; name=\"arr[]\"\r\n\r\n\r\n"
            . "--{$b}\r\nContent-Disposition: form-data; name=\"arr[]\"\r\n\r\nq\r\n"
            . "--{$b}\r\nContent-Disposition: form-data; name=\"arr[]\"\r\n\r\nlong-val\r\n"
            . "--{$b}--\r\n";
         [$StCache1, $ReqCache1] = $RunMultipart("--{$b}", $cacheBody, 0);
         [$StCache5, $ReqCache5] = $RunMultipart("--{$b}", $cacheBody, 5);
         $expectedCache = [
            'f' => 'final',
            'g' => '2',
            'abcd' => 'p4',
            'a' => ['b' => 'v2'],
            'abcde' => 'p5',
            'x&y=1' => 'e2',
            'arr' => ['', 'q', 'long-val'],
         ];

         // Direct collect() invocation on mid-chunk 413 BEFORE decode() calls abort() (non-vacuous TP-5 proof!)
         $DecDirect = new Decoder_Downloading;
         $DecDirect->init("--{$b}");
         $ReqDirect = new Request;
         $ReqDirect->reset();
         $DecDirect->Request = $ReqDirect;
         $directBody = str_repeat("Content-Disposition: form-data; name=\"f\"\r\n\r\nx\r\n--{$b}\r\n", 10);
         $directOffset = 0;
         $directHdrRaw = '';
         $CollectRef = new ReflectionMethod(Decoder_Downloading::class, 'collect');
         $directStatus = $CollectRef->invokeArgs($DecDirect, [
            $directBody,
            strlen($directBody),
            &$directOffset,
            "\r\n--{$b}",
            strlen("\r\n--{$b}"),
            true,
            8_192,
            5,
            65_536,
            10_485_760,
            1_000,
            64,
            &$directHdrRaw,
         ]);
         $directNoFlush = $directStatus === 413
            && (new ReflectionProperty(Decoder_Downloading::class, 'fields'))->getValue($DecDirect) === []
            && (new ReflectionProperty(Decoder_Downloading::class, 'fieldsEncoded'))->getValue($DecDirect) === '';
         $DecDirect->disconnect();

         // Tight-budget Bodies accounting for repeated consecutive plain & bracketed/encoded field names (TP-5)
         $repPlainChunk = str_repeat("--{$b}\r\nContent-Disposition: form-data; name=\"f\"\r\n\r\nv\r\n", 500) . "--{$b}\r\n";
         $RunRepBudget = static function (string $chunk, int $budget) use ($b, $MakePackage): array {
            Bodies::$maxWorkerBodySize = $budget;
            $ReqR = new Request;
            $ReqR->reset();
            $ReqR->Body->length = strlen($chunk) + 64;
            $ReqR->Body->waiting = true;
            $DecR = new Decoder_Downloading;
            $DecR->init("--{$b}");
            $DecR->Request = $ReqR;
            $PkgR = $MakePackage();
            $PkgR->Decoder = $DecR;
            $StR = $DecR->decode($PkgR, $chunk, strlen($chunk));
            $nodesVal = (new ReflectionProperty(Decoder_Downloading::class, 'nodes'))->getValue($DecR);
            $keysVal = (new ReflectionProperty(Decoder_Downloading::class, 'keysBlocks'))->getValue($DecR);
            $DecR->disconnect();

            return [$StR, $nodesVal, $keysVal, $PkgR->Decoder === null];
         };
         [$stRep503, , , $repDecCleared] = $RunRepBudget($repPlainChunk, 120_000);
         [$stRepOk, $repNodes, $repKeys] = $RunRepBudget($repPlainChunk, 200_000);
         // 16-byte (8..71 bin) and 80-byte (> 71 bin) repeated plain names on consecutive cache hits (TP-R12-3)
         $name16 = 'field_16_bytes_x';
         $name80 = str_repeat('k', 80);
         $rep16Chunk = str_repeat("--{$b}\r\nContent-Disposition: form-data; name=\"{$name16}\"\r\n\r\nv\r\n", 50) . "--{$b}\r\n";
         $rep80Chunk = str_repeat("--{$b}\r\nContent-Disposition: form-data; name=\"{$name80}\"\r\n\r\nv\r\n", 50) . "--{$b}\r\n";
         [$stRep16Ok, $rep16Nodes, $rep16Keys] = $RunRepBudget($rep16Chunk, 64 * 1024 * 1024);
         [$stRep80Ok, $rep80Nodes, $rep80Keys] = $RunRepBudget($rep80Chunk, 64 * 1024 * 1024);
         $BlockRef = new ReflectionMethod(Decoder_Downloading::class, 'block');
         $block80 = $BlockRef->invoke(null, 80);
         $repBrackChunk = str_repeat("--{$b}\r\nContent-Disposition: form-data; name=\"a[b][c]\"\r\n\r\nv\r\n", 20) . "--{$b}\r\n";
         [$stBrackOk, $brackNodes, $brackKeys] = $RunRepBudget($repBrackChunk, 64 * 1024 * 1024);
         Bodies::$maxWorkerBodySize = 64 * 1024 * 1024;
         $repAccountingOk = $stRep503 === States::Rejected
            && $repDecCleared
            && $stRepOk === States::Incomplete
            && $repNodes === 500
            && $repKeys === 500 * 64
            && $stRep16Ok === States::Incomplete
            && $rep16Nodes === 50
            && $rep16Keys === 50 * 80
            && $stRep80Ok === States::Incomplete
            && $rep80Nodes === 50
            && $rep80Keys === 50 * $block80
            && $stBrackOk === States::Incomplete
            && $brackNodes === 60
            && $brackKeys > 0
            && isSet($ReqCache1->fields['x']) === false;
         Request::$maxMultipartFields = $oldMaxFields;

         yield new Assertion(
            description: 'H-HSC-35: Decoder_Downloading consecutive-name cache matches single/split parses, skips field flush on direct collect() 413, clears Decoder on reject, and enforces Bodies accounting on repeated names',
            fallback: json_encode([$StCache1->name, $StCache5->name, $directNoFlush, $directStatus, $repAccountingOk, $stRep503->name, $stRepOk->name, $repNodes, $repKeys, $brackNodes, $brackKeys])
         )
            ->expect([
               $StCache1 === States::Complete,
               $StCache5 === States::Complete,
               $ReqCache1->fields,
               $ReqCache5->fields,
               $directNoFlush,
               $repAccountingOk,
               TCP_Server_CLI::$pendingBytes === 0,
            ])
            ->to->be([true, true, $expectedCache, $expectedCache, true, true, true])
            ->assert();

         // @@ B1) Request JSON fast-skip boundary & bignum decode (H-HSC-36)
         $ValidatedProp->setValue(null, null);
         $bignum = '{"n":' . str_repeat('9', 100_000) . '}';
         $ReqBig = new Request;
         $ReqBig->reset();
         $ReqBig->Header->adopt(['content-type' => 'application/json']);
         $ReqBig->Body->raw = $bignum;
         $ReqBig->Body->length = strlen($bignum);
         $ReqBig->Body->downloaded = strlen($bignum);

         $bigCheck = $ReqBig->check();
         $bigMap = $ValidatedProp->getValue(null);
         $bigCached = ($bigMap !== null && isSet($bigMap[$ReqBig])) ? $bigMap[$ReqBig] : null;
         $bigFields = $ReqBig->receive();

         // Exact fast-skip cutoff boundary: intdiv(share - 2 MiB, 200) skips, +1 byte validates & caches
         $share = intdiv(TCP_Server_CLI::$maxWorkerPendingBytes, 2);
         $cutoff = intdiv($share - 2_097_152, 200);
         $atCutoff = '"' . str_repeat('a', $cutoff - 2) . '"';
         $overCutoff = '"' . str_repeat('a', $cutoff - 1) . '"';

         $ReqCut = new Request;
         $ReqCut->reset();
         $ReqCut->Header->adopt(['content-type' => 'application/json']);
         $ReqCut->Body->raw = $atCutoff;
         $ReqCut->Body->length = strlen($atCutoff);
         $ReqCut->Body->downloaded = strlen($atCutoff);
         $cutCheck = $ReqCut->check();
         $cutMap = $ValidatedProp->getValue(null);
         $cutSkippedCache = $cutMap === null || isSet($cutMap[$ReqCut]) === false;

         $ReqCut->Body->raw = $overCutoff;
         $ReqCut->Body->length = strlen($overCutoff);
         $ReqCut->Body->downloaded = strlen($overCutoff);
         $overCheck = $ReqCut->check();
         $overMap = $ValidatedProp->getValue(null);
         $overPopulatedCache = $overMap !== null
            && isSet($overMap[$ReqCut])
            && $overMap[$ReqCut] === [$overCutoff, true];

         // Small invalid JSON under default budget: check() fast-skips, input() returns []
         $ReqSmallBad = new Request;
         $ReqSmallBad->reset();
         $ReqSmallBad->Header->adopt(['content-type' => 'application/json']);
         $ReqSmallBad->Body->raw = '{"broken":';
         $ReqSmallBad->Body->length = 10;
         $ReqSmallBad->Body->downloaded = 10;

         yield new Assertion(
            description: 'H-HSC-36: 100k json-bignum and exact cutoff fast-skip check(), cutoff+1 caches verdict in WeakMap, and small invalid JSON returns []'
         )
            ->expect([
               $bigCheck,
               $bigCached === null,
               is_array($bigFields) && isSet($bigFields['n']),
               $cutCheck && $cutSkippedCache,
               $overCheck && $overPopulatedCache,
               $ReqSmallBad->check(),
               $ReqSmallBad->receive(),
            ])
            ->to->be([true, true, true, true, true, true, []])
            ->assert();
         $ReqCut->reset();
         $cutResetNulled = $ValidatedProp->getValue(null) === null;

         // @@ B2) Large JSON (> cutoff): caches verdict in WeakMap, honors cached verdict in input(),
         //        never pins 413-rejected bodies, releases automatically when Request leaves scope,
         //        guards un-checked cache-miss 1.16 MB unterminated [[0],… (< 1 MiB peak!), clears in scrub/reset
         $largeValid = '[' . str_repeat('1,', 100_000) . '1]'; // ~200 KiB
         $ReqLarge = new Request;
         $ReqLarge->reset();
         $ReqLarge->Header->adopt(['content-type' => 'application/json']);
         $ReqLarge->Body->raw = $largeValid;
         $ReqLarge->Body->length = strlen($largeValid);
         $ReqLarge->Body->downloaded = strlen($largeValid);

         $largeCheck = $ReqLarge->check();
         $map = $ValidatedProp->getValue(null);
         $cachedAfterCheck = $map !== null
            && isSet($map[$ReqLarge])
            && $map[$ReqLarge] === [$largeValid, true];
         $ReqLarge->Body->input = $largeValid;
         $largeDecoded = $ReqLarge->input();

         // Prove input() ACTUALLY consumes cached verdict: poison WeakMap entry jsonValid=false on valid large string -> returns []
         $map[$ReqLarge] = [$largeValid, false];
         $cachedFalseHonored = $ReqLarge->input() === [];

         // Middleware mutates input to invalid JSON -> identity miss -> returns []
         $ReqLarge->Body->input = '{mutated_broken';
         $mutatedBad = $ReqLarge->input();
         // Middleware mutates input to different valid JSON -> identity miss -> decodes new JSON
         $ReqLarge->Body->input = '{"ok":42}';
         $mutatedOk = $ReqLarge->input();

         // 413-rejected JSON bomb ($least > $share) MUST drop any pre-existing stale entry in $ValidatedJson (Test Proof #3, R2-D12)
         $bomb = '[' . str_repeat('[0],', 199_999) . '[0]]'; // ~800 KiB -> > 32 MiB share
         $ReqBomb = new Request;
         $ReqBomb->reset();
         $ReqBomb->Header->adopt(['content-type' => 'application/json']);
         $ReqBomb->Body->raw = $largeValid;
         $ReqBomb->Body->length = strlen($largeValid);
         $ReqBomb->Body->downloaded = strlen($largeValid);
         $ReqBomb->check();
         $bombHadCached = isSet($ValidatedProp->getValue(null)[$ReqBomb]);
         $ReqBomb->Body->raw = $bomb;
         $ReqBomb->Body->length = strlen($bomb);
         $ReqBomb->Body->downloaded = strlen($bomb);
         $bombRefused = $ReqBomb->check() === false;
         $bombNotPinned = $bombHadCached && isSet($ValidatedProp->getValue(null)[$ReqBomb]) === false;
         unset($bomb, $ReqBomb);

         // Cache-miss OOM guard (Test Proof #4): un-checked 1.16 MB unterminated [[0],… MUST peak < 1 MiB in input()!
         $unterm = '[' . str_repeat('[0],', 289_999) . '[0]'; // ~1.16 MB, missing closing ]
         $ReqUnterm = new Request;
         $ReqUnterm->reset();
         $ReqUnterm->Header->adopt(['content-type' => 'application/json']);
         $ReqUnterm->Body->input = $unterm;
         gc_collect_cycles();
         $baseMem = memory_get_usage(false);
         memory_reset_peak_usage();
         $untermOut = $ReqUnterm->input();
         $untermPeak = memory_get_peak_usage(false) - $baseMem;
         unset($unterm, $ReqUnterm);
         $cacheMissOomGuarded = $untermOut === [] && $untermPeak < 1_048_576;

         // Large invalid JSON: check() caches false, input() hits cache and returns []
         $largeInvalid = '[' . str_repeat('1,', 100_000);
         $ReqLargeBad = new Request;
         $ReqLargeBad->reset();
         $ReqLargeBad->Header->adopt(['content-type' => 'application/json']);
         $ReqLargeBad->Body->raw = $largeInvalid;
         $ReqLargeBad->Body->length = strlen($largeInvalid);
         $ReqLargeBad->Body->downloaded = strlen($largeInvalid);
         $largeBadCheck = $ReqLargeBad->check();
         $mapBad = $ValidatedProp->getValue(null);
         $largeBadCached = $mapBad !== null
            && isSet($mapBad[$ReqLargeBad])
            && $mapBad[$ReqLargeBad] === [$largeInvalid, false];
         $ReqLargeBad->Body->input = $largeInvalid;
         $largeBadInput = $ReqLargeBad->input();

         // Scope-exit WeakMap release WITHOUT calling scrub()/reset() (Test Proof #9)
         $countBeforeScope = count($ValidatedProp->getValue(null));
         $ReqScoped = new Request;
         $ReqScoped->reset();
         $ReqScoped->Header->adopt(['content-type' => 'application/json']);
         $ReqScoped->Body->raw = $largeValid;
         $ReqScoped->Body->length = strlen($largeValid);
         $ReqScoped->Body->downloaded = strlen($largeValid);
         $ReqScoped->check();
         $countInScope = count($ValidatedProp->getValue(null));
         unset($ReqScoped);
         $scopeEvicted = $countInScope === $countBeforeScope + 1
            && count($ValidatedProp->getValue(null)) === $countBeforeScope;

         // Reused Request holding a cached WeakMap entry MUST drop it on 413 via BOTH $least > $share AND walk() > $share!
         $ReqReuse413 = new Request;
         $ReqReuse413->reset();
         $ReqReuse413->Header->adopt(['content-type' => 'application/json']);
         $ReqReuse413->Body->raw = $largeValid;
         $ReqReuse413->Body->length = strlen($largeValid);
         $ReqReuse413->Body->downloaded = strlen($largeValid);
         $ReqReuse413->check();
         $hadCachedBefore413 = isSet($ValidatedProp->getValue(null)[$ReqReuse413]);
         // Build a > 153 KiB JSON object with first key "0" that passes $least <= $share (~288 KiB <= 750 KiB) and triggers walk() > $share (~1.6 MiB > 750 KiB)
         $walkParts = '';
         for ($k = 0; $k < 18_000; $k++) {
            $walkParts .= '"' . ($k * 1_000) . '":0,';
         }
         $walkBomb = '{' . $walkParts . '"z":0}';
         $oldMaxWork = TCP_Server_CLI::$maxWorkerPendingBytes;
         TCP_Server_CLI::$maxWorkerPendingBytes = 1_500_000;
         $ReqReuse413->Body->raw = $walkBomb;
         $ReqReuse413->Body->length = strlen($walkBomb);
         $ReqReuse413->Body->downloaded = strlen($walkBomb);
         $walkBombRefused = $ReqReuse413->check() === false;
         $walkBombDroppedStale = $hadCachedBefore413
            && isSet($ValidatedProp->getValue(null)[$ReqReuse413]) === false;
         TCP_Server_CLI::$maxWorkerPendingBytes = $oldMaxWork;
         unset($walkParts, $walkBomb, $ReqReuse413);

         // Request::assume() clears WeakMap cache (Correctness #4)
         $ReqAssume = new Request;
         $ReqAssume->reset();
         $ReqAssume->Header->adopt(['content-type' => 'application/json']);
         $ReqAssume->Body->raw = $largeValid;
         $ReqAssume->Body->length = strlen($largeValid);
         $ReqAssume->Body->downloaded = strlen($largeValid);
         $ReqAssume->check();
         $inBeforeAssume = isSet($ValidatedProp->getValue(null)[$ReqAssume]);
         $TemplateReq = new Request;
         $pAss = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $ConnAss = new Connection($pAss[0], '127.0.0.1', 0, secure: false);
         $ReqAssume->assume($TemplateReq, $ConnAss);
         $assumeCleared = $inBeforeAssume && isSet($ValidatedProp->getValue(null)[$ReqAssume]) === false;
         $ConnAss->close();
         @fclose($pAss[1]);

         // clone Request automatically has no WeakMap cache entry; scrub() and reset() clear it and release the empty WeakMap back to null
         $ClonedLarge = clone $ReqLarge;
         $cloneEmpty = isSet($ValidatedProp->getValue(null)[$ClonedLarge]) === false;
         $ReqLarge->scrub();
         $scrubMap = $ValidatedProp->getValue(null);
         $scrubCleared = $scrubMap === null || isSet($scrubMap[$ReqLarge]) === false;
         $ReqLargeBad->reset();
         $resetCleared = $ValidatedProp->getValue(null) === null;

         // TP-5: Verify ALL remaining 5 teardown paths (scrub, assume, $shape === null, $least > $share, walk() > $share)
         //       drop an empty WeakMap back to null when removing the sole cached Request!
         $PrimeSole = static function () use ($largeValid, $ValidatedProp): Request {
            $Req = new Request;
            $Req->reset();
            $Req->Header->adopt(['content-type' => 'application/json']);
            $Req->Body->raw = $largeValid;
            $Req->Body->length = strlen($largeValid);
            $Req->Body->downloaded = strlen($largeValid);
            $Req->check();
            return $Req;
         };
         $SoleScrub = $PrimeSole();
         $SoleScrub->scrub();
         $soleScrubNull = $ValidatedProp->getValue(null) === null;

         $SoleAssume = $PrimeSole();
         $pSoleA = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $ConnSoleA = new Connection($pSoleA[0], '127.0.0.1', 0, secure: false);
         $SoleAssume->assume(new Request, $ConnSoleA);
         $soleAssumeNull = $ValidatedProp->getValue(null) === null;
         $ConnSoleA->close();
         @fclose($pSoleA[1]);

         $SolePcre = $PrimeSole();
         $oldBacktrack = ini_get('pcre.backtrack_limit');
         $SolePcre->Body->raw = '{"a":"' . str_repeat('x', 200_000) . '"}';
         $SolePcre->Body->length = strlen($SolePcre->Body->raw);
         $SolePcre->Body->downloaded = $SolePcre->Body->length;
         ini_set('pcre.backtrack_limit', '1');
         try {
            $pcreRefused = $SolePcre->check() === false;
         }
         finally {
            if ($oldBacktrack !== false) {
               ini_set('pcre.backtrack_limit', $oldBacktrack);
            }
         }
         $solePcreNull = $pcreRefused && $ValidatedProp->getValue(null) === null;

         $SoleLeast = $PrimeSole();
         $soleBomb = '[' . str_repeat('[0],', 199_999) . '[0]]';
         $SoleLeast->Body->raw = $soleBomb;
         $SoleLeast->Body->length = strlen($soleBomb);
         $SoleLeast->Body->downloaded = strlen($soleBomb);
         $soleLeastNull = $SoleLeast->check() === false && $ValidatedProp->getValue(null) === null;
         unset($soleBomb);

         $SoleWalk = $PrimeSole();
         $soleWalkParts = '';
         for ($k = 0; $k < 18_000; $k++) {
            $soleWalkParts .= '"' . ($k * 1_000) . '":0,';
         }
         $soleWalkBomb = '{' . $soleWalkParts . '"z":0}';
         $oldMaxWorkSole = TCP_Server_CLI::$maxWorkerPendingBytes;
         TCP_Server_CLI::$maxWorkerPendingBytes = 1_500_000;
         $SoleWalk->Body->raw = $soleWalkBomb;
         $SoleWalk->Body->length = strlen($soleWalkBomb);
         $SoleWalk->Body->downloaded = strlen($soleWalkBomb);
         $soleWalkNull = $SoleWalk->check() === false && $ValidatedProp->getValue(null) === null;
         TCP_Server_CLI::$maxWorkerPendingBytes = $oldMaxWorkSole;
         unset($soleWalkParts, $soleWalkBomb, $SoleScrub, $SoleAssume, $SolePcre, $SoleLeast, $SoleWalk);

         $allSixNullTeardowns = $cutResetNulled
            && $resetCleared
            && $soleScrubNull
            && $soleAssumeNull
            && $solePcreNull
            && $soleLeastNull
            && $soleWalkNull;

         yield new Assertion(
            description: 'H-HSC-36: WeakMap JSON cache is honored by input(), auto-evicts on scope exit, drops stale entries on 413 ($least & walk()), un-checked 1.16 MB unterminated input() peaks < 1 MiB, and all 6 teardown paths release empty WeakMap to null',
            fallback: "untermPeak={$untermPeak} cachedFalse=" . json_encode($cachedFalseHonored) . ' bomb=' . json_encode([$bombRefused, $bombNotPinned, $scopeEvicted, $walkBombRefused, $walkBombDroppedStale, $assumeCleared]) . ' null6=' . json_encode([$cutResetNulled, $resetCleared, $soleScrubNull, $soleAssumeNull, $solePcreNull, $soleLeastNull, $soleWalkNull])
         )
            ->expect([
               $largeCheck,
               $cachedAfterCheck,
               is_array($largeDecoded) && count($largeDecoded) === 100_001,
               $cachedFalseHonored,
               $mutatedBad,
               $mutatedOk,
               $bombRefused && $bombNotPinned,
               $scopeEvicted,
               $walkBombRefused && $walkBombDroppedStale,
               $assumeCleared,
               $cacheMissOomGuarded,
               $largeBadCheck,
               $largeBadCached,
               $largeBadInput,
               $cloneEmpty,
               $scrubCleared,
               $allSixNullTeardowns,
            ])
            ->to->be([true, true, true, true, [], ['ok' => 42], true, true, true, true, true, true, true, [], true, true, true])
            ->assert();

         // @@ C) Decoder_HTTP2 CVE-2019-9518 empty non-END_STREAM DATA flood cap + CONTROL_WINDOW reset (H-HSC-38)
         $BootH2 = static function () use ($Server): array {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            stream_set_blocking($pair[1], false);

            new Connections($Server);
            $Connection = new Connection($pair[0], '127.0.0.1', 0, secure: false);
            $Decoder = new Decoder_HTTP2;
            $Connection->Decoder = $Decoder;

            // Complete client preface + empty SETTINGS
            $preface = HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '');
            $Decoder->decode($Connection, $preface, strlen($preface));
            // Drain initial server SETTINGS + ACK
            @fread($pair[1], 65_536);

            return [$pair, $Connection, $Decoder];
         };

         $ExtractGoawayError = static function (string $wire): null|int {
            $off = 0;
            $len = strlen($wire);
            while ($off + 9 <= $len) {
               $fLen = (ord($wire[$off]) << 16) | (ord($wire[$off + 1]) << 8) | ord($wire[$off + 2]);
               $fType = ord($wire[$off + 3]);
               if ($off + 9 + $fLen > $len) {
                  break;
               }
               if ($fType === HTTP2::FRAME_GOAWAY && $fLen >= 8) {
                  $parts = unpack('Nlast/Nerr', substr($wire, $off + 9, 8));

                  return is_array($parts) ? (int) $parts['err'] : null;
               }
               $off += 9 + $fLen;
            }

            return null;
         };

         $Hpack = new HPACK;
         $postHeaders = $Hpack->encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':authority', 'localhost'],
            [':path', '/parse'],
         ]);

         // C1: 32 empty non-END_STREAM DATA frames pass; after 10 s CONTROL_WINDOW reset, another 32 pass; 33rd triggers GOAWAY(ENHANCE_YOUR_CALM)
         [$pair1, $Conn1, $Dec1] = $BootH2();
         try {
            $openStream = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, $postHeaders);
            $emptyData = Frame::pack(HTTP2::FRAME_DATA, 0, 1, '');
            $burst32 = $openStream . str_repeat($emptyData, 32);
            $st32 = $Dec1->decode($Conn1, $burst32, strlen($burst32));
            $aliveAt32 = $st32 !== States::Rejected && $Conn1->status === Connections::STATUS_ESTABLISHED;
            @fread($pair1[1], 65_536);

            // Backdate emptyWindow by 10 s (CONTROL_WINDOW) -> counter resets and another 32 pass
            $WindowProp = new ReflectionProperty(Decoder_HTTP2::class, 'emptyWindow');
            $WindowProp->setValue($Dec1, (int) $WindowProp->getValue($Dec1) - 10);
            $burstNext32 = str_repeat($emptyData, 32);
            $stWindow32 = $Dec1->decode($Conn1, $burstNext32, strlen($burstNext32));
            $aliveAfterReset32 = $stWindow32 !== States::Rejected && $Conn1->status === Connections::STATUS_ESTABLISHED;
            @fread($pair1[1], 65_536);

            // 33rd in the new window triggers GOAWAY(ENHANCE_YOUR_CALM) and rejects/lingers or closes
            $st33 = $Dec1->decode($Conn1, $emptyData, strlen($emptyData));
            $closedAt33 = $st33 === States::Rejected
               && $Conn1->rejected === true
               && ($Conn1->lingering > 0 || $Conn1->status > Connections::STATUS_ESTABLISHED);
            $wire33 = (string) @fread($pair1[1], 65_536);
            $err33 = $ExtractGoawayError($wire33);
         }
         finally {
            $Dec1->disconnect();
            $Conn1->close();
            if (is_resource($pair1[1])) {
               @fclose($pair1[1]);
            }
         }

         // C2: 40 empty DATA frames WITH FLAG_END_STREAM (normal empty bodies) are NEVER penalized
         [$pair2, $Conn2, $Dec2] = $BootH2();
         try {
            $batch = '';
            for ($s = 1; $s <= 79; $s += 2) {
               $batch .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $s, $postHeaders);
               $batch .= Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $s, '');
            }
            $stEnd = $Dec2->decode($Conn2, $batch, strlen($batch));
            $endStreamAllowed = $stEnd !== States::Rejected
               && $Conn2->status === Connections::STATUS_ESTABLISHED
               && $ExtractGoawayError((string) @fread($pair2[1], 65_536)) === null;
         }
         finally {
            $Dec2->disconnect();
            $Conn2->close();
            if (is_resource($pair2[1])) {
               @fclose($pair2[1]);
            }
         }

         // C3: 40 non-empty DATA frames (1 byte each, flags=0) on one stream are NEVER penalized
         [$pair3, $Conn3, $Dec3] = $BootH2();
         try {
            $nonEmpty = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, $postHeaders)
               . str_repeat(Frame::pack(HTTP2::FRAME_DATA, 0, 1, 'a'), 40);
            $stNon = $Dec3->decode($Conn3, $nonEmpty, strlen($nonEmpty));
            $nonEmptyAllowed = $stNon !== States::Rejected
               && $Conn3->status === Connections::STATUS_ESTABLISHED
               && $ExtractGoawayError((string) @fread($pair3[1], 65_536)) === null;
         }
         finally {
            $Dec3->disconnect();
            $Conn3->close();
            if (is_resource($pair3[1])) {
               @fclose($pair3[1]);
            }
         }

         yield new Assertion(
            description: 'H-HSC-38: Decoder_HTTP2 caps empty non-END_STREAM DATA at 32 per 10 s window -> GOAWAY(ENHANCE_YOUR_CALM) while sparing END_STREAM and non-empty DATA',
            fallback: "alive32={$aliveAt32} reset32={$aliveAfterReset32} closed33={$closedAt33} err33=" . ($err33 ?? 'null')
         )
            ->expect([
               $aliveAt32,
               $aliveAfterReset32,
               $closedAt33,
               $err33 === Errors::EnhanceYourCalm->value,
               $endStreamAllowed,
               $nonEmptyAllowed,
            ])
            ->to->be([true, true, true, true, true, true])
            ->assert();

         // @@ D) Response::defer() synchronous $Hold fast-release (0 monotonic timers when carry==='' && !close) vs deferred fallback (carry!=='' / Connection: close)
         $HoldPeers = new class extends Connections {
            public function __construct () {}
         };
         $SelectSpy = new class ($HoldPeers) extends Select {
            // * Metadata
            public int $monoDefers = 0;

            public function defer (float|int $deadline, Closure $Callback): int
            {
               if (is_int($deadline)) {
                  $this->monoDefers++;
               }

               return parent::defer($deadline, $Callback);
            }
         };
         // TP-7: destroy the orphaned HTTP_Server_CLI Poll before overwriting TCP_Server_CLI::$Event!
         if ($ServerEvent !== null && $ServerEvent !== $OldEvent) {
            $ServerEvent->destroy();
            $ServerEvent = null;
         }
         TCP_Server_CLI::$Event = $SelectSpy;
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Decoders = [];
         $WPI->Router = new Router;
         $WPI->Request = new Request;
         $WPI->Response = new Response;
         $PoolProp->setValue(null, []);
         Response::$deferredTimeout = 0;

         $HoldState = (object) [
            'open' => false,
            'seenOnFinish' => [],
            'monoDefersOnFinish' => [],
            'Exchanges' => [],
         ];
         $HoldEncoder = new class implements ServerEncoder {
            public static null|Closure $Handler = null;

            public static function encode (ServerPackages $Package, null|int &$length): string
            {
               $Handler = self::$Handler;
               $wire = $Handler === null ? '' : $Handler(HTTP_Server_CLI::$Request, $Package);
               $length = strlen($wire);

               return $wire;
            }
         };
         $HoldEncoder::$Handler = static function (Request $Req, ServerPackages $Pkg) use ($HoldState, $SelectSpy): string {
            $path = $Req->URI;
            if (str_starts_with($path, '/echo')) {
               $body = "echo:{$path}";

               return "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\n\r\n{$body}";
            }

            $Exchange = new Exchange;
            Exchange::admit($Req, $Exchange);
            $HoldState->Exchanges[$path] = $Exchange;
            $Res = new Response;
            $Res->reset($Pkg, $Req);
            $Res->defer(static function (Response $Deferred) use ($HoldState, $path): void {
               while ($HoldState->open === false) {
                  $Deferred->wait();
               }
               $Deferred->Body->raw = "deferred:{$path}";
            });
            $Exchange->observe(static function () use ($Pkg, $HoldState, $SelectSpy, $path): void {
               $HoldState->seenOnFinish[$path] = $Pkg->Decoder === null ? 'null' : $Pkg->Decoder::class;
               $HoldState->monoDefersOnFinish[$path] = $SelectSpy->monoDefers;
            });

            return '';
         };
         TCP_Server_CLI::$Encoder = $HoldEncoder;

         $RunSelect = static function (Select $Loop, Closure $Done): void {
            $limit = microtime(true) + 1.5;
            do {
               $Loop->defer(microtime(true) + 0.005, static function () use ($Loop): void {
                  $Loop->loop = false;
               });
               $Loop->loop = true;
               try {
                  $Loop->loop();
               }
               catch (Throwable) {
                  break;
               }
            } while ($Done() === false && microtime(true) < $limit);
         };

         $OpenHoldPair = static function (int $port) use (&$CleanupConns, &$CleanupSocks): array {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            stream_set_blocking($pair[1], false);
            stream_set_read_buffer($pair[0], 0);
            $CleanupSocks[] = $pair[1];
            $Conn = new Connection($pair[0], '127.0.0.1', $port, secure: false);
            $CleanupConns[] = $Conn;

            return [$Conn, $pair[0], $pair[1]];
         };

         // D1: Fast path (carry === '', keep-alive): 0 monotonic timers armed, $Decoder === null synchronously inside Exchange::finish(), follow-up /echo works!
         $SelectSpy->monoDefers = 0;
         $HoldState->open = false;
         [$ConnD1, $svD1, $clD1] = $OpenHoldPair(41431);
         fwrite($clD1, "GET /fast HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $ConnD1->reading($svD1);
         $d1HeldBefore = $ConnD1->Decoder instanceof Decoder_Holding;
         $HoldState->open = true;
         $wireD1 = '';
         $RunSelect($SelectSpy, static function () use (&$wireD1, $DrainSock, $clD1): bool {
            $wireD1 .= $DrainSock($clD1);

            return str_contains($wireD1, 'deferred:/fast');
         });
         $d1MonoDefers = $SelectSpy->monoDefers;
         $d1SyncCleared = ($HoldState->seenOnFinish['/fast'] ?? '') === 'null' && $ConnD1->Decoder === null;
         fwrite($clD1, "GET /echo1 HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $ConnD1->reading($svD1);
         $wireD1 .= $DrainSock($clD1);
         $d1Ok = $d1HeldBefore && $d1MonoDefers === 0 && $d1SyncCleared && str_contains($wireD1, 'echo:/echo1');
         $ConnD1->close();

         // D2: Slow path (pipelined carry !== ''): 1 monotonic timer armed, $Decoder stays Decoder_Holding at Exchange::finish(), responses arrive in exact order!
         $SelectSpy->monoDefers = 0;
         $HoldState->open = false;
         [$ConnD2, $svD2, $clD2] = $OpenHoldPair(41432);
         fwrite($clD2, "GET /pipe HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $ConnD2->reading($svD2);
         fwrite($clD2, "GET /echo2 HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $ConnD2->reading($svD2);
         $HoldState->open = true;
         $wireD2 = '';
         $RunSelect($SelectSpy, static function () use (&$wireD2, $DrainSock, $clD2): bool {
            $wireD2 .= $DrainSock($clD2);

            return str_contains($wireD2, 'echo:/echo2');
         });
         $d2MonoDefers = $SelectSpy->monoDefers;
         $d2DeferredHold = ($HoldState->seenOnFinish['/pipe'] ?? '') === Decoder_Holding::class && $ConnD2->Decoder === null;
         $d2OrderOk = str_contains($wireD2, 'deferred:/pipe')
            && str_contains($wireD2, 'echo:/echo2')
            && strpos($wireD2, 'deferred:/pipe') < strpos($wireD2, 'echo:/echo2');
         $d2Ok = $d2MonoDefers === 1 && $d2DeferredHold && $d2OrderOk;
         $ConnD2->close();

         // D3: Slow path (Connection: close with carry === ''): 1 monotonic timer armed, $Decoder stays Decoder_Holding at Exchange::finish(), connection closes/lingers!
         $SelectSpy->monoDefers = 0;
         $HoldState->open = false;
         [$ConnD3, $svD3, $clD3] = $OpenHoldPair(41433);
         fwrite($clD3, "GET /close HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
         $ConnD3->reading($svD3);
         $HoldState->open = true;
         $wireD3 = '';
         $RunSelect($SelectSpy, static function () use (&$wireD3, $DrainSock, $clD3): bool {
            $wireD3 .= $DrainSock($clD3);

            return str_contains($wireD3, 'deferred:/close');
         });
         $d3Ok = ($HoldState->monoDefersOnFinish['/close'] ?? -1) === 1
            && ($HoldState->seenOnFinish['/close'] ?? '') === Decoder_Holding::class
            && str_contains($wireD3, 'deferred:/close')
            && ($ConnD3->lingering > 0 || $ConnD3->status > Connections::STATUS_ESTABLISHED);
         $ConnD3->close();

         // TP-3 (D4-D7): Keep-alive with carry === '' MUST fall back to deferred timer when:
         // D4: Exchange finishes with $code === null (abandoned/cancelled -> closes/lingers!)
         $SelectSpy->monoDefers = 0;
         $HoldState->open = false;
         [$ConnD4, $svD4, $clD4] = $OpenHoldPair(41434);
         fwrite($clD4, "GET /abort HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $ConnD4->reading($svD4);
         $HoldState->Exchanges['/abort']->finish(null);
         $d4DeferArmed = ($HoldState->monoDefersOnFinish['/abort'] ?? -1) === 1
            && ($HoldState->seenOnFinish['/abort'] ?? '') === Decoder_Holding::class;
         $RunSelect($SelectSpy, static fn (): bool => $ConnD4->lingering > 0 || $ConnD4->status > Connections::STATUS_ESTABLISHED);
         $d4Ok = $d4DeferArmed && ($ConnD4->lingering > 0 || $ConnD4->status > Connections::STATUS_ESTABLISHED);
         $ConnD4->close();

         // D5: Slot replaced ($Decoder = Decoder_Streaming, e.g. SSE) -> slow path, NEVER overwritten to null!
         $SelectSpy->monoDefers = 0;
         $HoldState->open = false;
         [$ConnD5, $svD5, $clD5] = $OpenHoldPair(41435);
         fwrite($clD5, "GET /sse HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $ConnD5->reading($svD5);
         $StreamDec = new Decoder_Streaming;
         $ConnD5->Decoder = $StreamDec;
         $HoldState->Exchanges['/sse']->finish(200);
         $d5Ok = ($HoldState->monoDefersOnFinish['/sse'] ?? -1) === 1
            && $ConnD5->Decoder === $StreamDec;
         $ConnD5->close();

         // D6: closeAfterWrite / closeAfterDrain set on keep-alive with carry === '' -> slow path!
         $SelectSpy->monoDefers = 0;
         $HoldState->open = false;
         [$ConnD6, $svD6, $clD6] = $OpenHoldPair(41436);
         fwrite($clD6, "GET /caw HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $ConnD6->reading($svD6);
         $ConnD6->closeAfterWrite = true;
         $HoldState->Exchanges['/caw']->finish(200);
         $d6Ok = ($HoldState->monoDefersOnFinish['/caw'] ?? -1) === 1
            && ($HoldState->seenOnFinish['/caw'] ?? '') === Decoder_Holding::class;
         $ConnD6->close();

         // D7: gathering === true on keep-alive with carry === '' -> slow path!
         $SelectSpy->monoDefers = 0;
         $HoldState->open = false;
         [$ConnD7, $svD7, $clD7] = $OpenHoldPair(41437);
         fwrite($clD7, "GET /gather HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $ConnD7->reading($svD7);
         $GatheringProp = new ReflectionProperty(Packages::class, 'gathering');
         $GatheringProp->setValue($ConnD7, true);
         $HoldState->Exchanges['/gather']->finish(200);
         $GatheringProp->setValue($ConnD7, false);
         $d7Ok = ($HoldState->monoDefersOnFinish['/gather'] ?? -1) === 1
            && ($HoldState->seenOnFinish['/gather'] ?? '') === Decoder_Holding::class;
         $ConnD7->close();

         $SelectSpy->destroy();

         yield new Assertion(
            description: 'Response::defer() releases Decoder_Holding synchronously with 0 monotonic timers when carry is empty and keep-alive, while deferring on carry, Connection: close, null code, replaced Decoder, closeAfterWrite, and gathering',
            fallback: json_encode([$d1Ok, $d2Ok, $d3Ok, $d4Ok, $d5Ok, $d6Ok, $d7Ok, $HoldState->seenOnFinish, $HoldState->monoDefersOnFinish])
         )
            ->expect([
               $d1Ok,
               $d2Ok,
               $d3Ok,
               $d4Ok,
               $d5Ok,
               $d6Ok,
               $d7Ok,
            ])
            ->to->be([true, true, true, true, true, true, true])
            ->assert();
      }
      finally {
         foreach ($CleanupConns as $CleanConn) {
            try {
               $CleanConn->close();
            }
            catch (Throwable) {}
         }
         foreach ($CleanupSocks as $CleanSock) {
            if (is_resource($CleanSock)) {
               @fclose($CleanSock);
            }
         }
         if ($followScheme !== '') {
            @stream_wrapper_unregister($followScheme);
         }
         if ($HoldEncoder !== null) {
            $HoldEncoder::$Handler = null;
         }
         $ReqFile?->clean();
         $ValidatedProp->setValue(null, $oldValidatedJson);
         $PoolProp->setValue(null, $OldPool);
         $ContextsProp->setValue(null, $OldContexts);
         Response::$deferredTimeout = $oldDeferredTimeout;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $OldDecoders;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         TCP_Server_CLI::$maxWorkerPendingBytes = $oldBudget;
         Bodies::$maxWorkerBodySize = $oldBodyBudget;
         Request::$maxMultipartFields = $oldMaxFields;
         Request::$maxMultipartHeaderSize = $oldMaxHeader;
         Request::$maxMultipartFieldSize = $oldMaxFieldSize;
         Request::$maxBodySize = $oldMaxBody;
         Buffers::reset();
         TCP_Server_CLI::$pendingBytes = $oldPendingBytes;
         Downloads::destroy();
         @unlink($dlCounter);
         @rmdir($dlDir);
         foreach ($savedConnStatics as $prop => $val) {
            (new ReflectionProperty(Connections::class, $prop))->setValue(null, $val);
         }
         if ($ServerEvent !== null && $ServerEvent !== $OldEvent) {
            $ServerEvent->destroy();
         }
         if (isSet(TCP_Server_CLI::$Event) && TCP_Server_CLI::$Event !== $OldEvent) {
            TCP_Server_CLI::$Event->destroy();
         }
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($OldRequest !== null) {
            HTTP_Server_CLI::$Request = $OldRequest;
         }
         if ($OldRouter !== null) {
            $WPI->Router = $OldRouter;
         }
         if ($OldAmbientReq !== null) {
            $WPI->Request = $OldAmbientReq;
         }
         if ($OldAmbientRes !== null) {
            $WPI->Response = $OldAmbientRes;
         }
         if ($OldServer !== null) {
            $WPI->Server = $OldServer;
         }
      }
   })
);
