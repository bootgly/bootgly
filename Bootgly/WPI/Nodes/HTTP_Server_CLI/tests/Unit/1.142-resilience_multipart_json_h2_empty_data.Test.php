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
use function count;
use function fclose;
use function file_get_contents;
use function fread;
use function gc_collect_cycles;
use function hrtime;
use function ini_get;
use function ini_set;
use function intdiv;
use function is_array;
use function is_resource;
use function is_string;
use function json_encode;
use function max;
use function memory_get_peak_usage;
use function memory_get_usage;
use function memory_reset_peak_usage;
use function mkdir;
use function ord;
use function rmdir;
use function str_repeat;
use function str_split;
use function str_starts_with;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function unpack;
use Generator;
use ReflectionProperty;

use const Bootgly\WPI;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;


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
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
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

      try {
         $Server = new HTTP_Server_CLI;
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
      }
      finally {
         $ReqFile?->clean();
         $ValidatedProp->setValue(null, $oldValidatedJson);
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
         if (isSet(TCP_Server_CLI::$Event) && TCP_Server_CLI::$Event !== $OldEvent) {
            TCP_Server_CLI::$Event->destroy();
         }
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($OldRequest !== null) {
            HTTP_Server_CLI::$Request = $OldRequest;
         }
         if ($OldServer !== null) {
            $WPI->Server = $OldServer;
         }
      }
   })
);
