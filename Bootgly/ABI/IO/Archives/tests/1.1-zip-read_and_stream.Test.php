<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ABI\IO;
use Bootgly\ABI\IO\Archives;
use Bootgly\ABI\IO\Archives\tests\fixtures\Builder;
use Bootgly\ABI\IO\Archives\Zip;
use Bootgly\ABI\IO\Archives\Zip\Refusal;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


require_once __DIR__ . '/fixtures/Builder.php';


return new Test(
   description: 'Zip reader: contract, stored/deflate streaming, normalization, data descriptors, comments, extensions, and zero disk writes',
   test: new Assertions(Case: function (): Generator {
      $directory = Temporaries::reserve('abi-archives-zip-read');
      $files = [];
      $archive = static function (array $entries, array $eocd = []) use ($directory, &$files): string {
         return $files[] = Builder::write($directory, $entries, $eocd);
      };
      $reason = static function (Closure $Call): string {
         try {
            $Call();

            return 'accepted';
         }
         catch (Refusal $Refusal) {
            return $Refusal->reason;
         }
      };

      try {
         // # Marker contract and empty archive
         $empty = $archive([]);
         $EmptyZip = new Zip($empty);
         yield new Assertion(description: 'Zip implements Archives and IO, and an empty archive lists zero entries')
            ->expect([
               $EmptyZip instanceof Archives,
               $EmptyZip instanceof IO,
               $EmptyZip->list(),
            ])
            ->to->be([true, true, []])
            ->assert();

         // # Stored and deflated (including 0-byte, multi-step > 4096 compressed, UTF-8 names, backslashes, directories)
         $HTML = '<!doctype html><html><head></head><body>' . str_repeat('<p>olá mundo — 日本語</p>', 200) . '</body></html>';
         $large = '';
         for ($i = 0; $i < 16_384; $i++) {
            $large .= pack('V', ($i * 2654435761) & 0xFFFFFFFF);
         }
         $main = $archive([
            ['path' => './', 'data' => '', 'method' => 0],
            ['path' => 'pack/', 'data' => '', 'method' => 0],
            ['path' => 'pack/index.html', 'data' => $HTML, 'method' => 8],
            ['path' => 'pack\\fonts\\a.woff2', 'data' => 'wOF2-bytes', 'method' => 0],
            ['path' => './pack/olá/config.json', 'data' => '{"ok":true}', 'method' => 8],
            ['path' => 'pack/empty-stored.txt', 'data' => '', 'method' => 0],
            ['path' => 'pack/empty-deflated.txt', 'data' => '', 'method' => 8],
            ['path' => 'pack/multi-step.txt', 'data' => $large, 'method' => 8],
            ['path' => 'pack/module.mjs', 'data' => 'export {}', 'method' => 8],
         ]);
         $beforeSnapshot = scandir($directory);

         $Zip = new Zip($main);
         $entries = $Zip->list();
         yield new Assertion(description: 'directories omitted; backslashes normalized; ./ dropped; UTF-8 preserved; .mjs skipped by default')
            ->expect(array_map(
               static fn (array $entry): array => [$entry['path'], $entry['method'], $entry['skipped']],
               $entries
            ))
            ->to->be([
               ['pack/index.html', 8, null],
               ['pack/fonts/a.woff2', 0, null],
               ['pack/olá/config.json', 8, null],
               ['pack/empty-stored.txt', 0, null],
               ['pack/empty-deflated.txt', 8, null],
               ['pack/multi-step.txt', 8, null],
               ['pack/module.mjs', 8, 'extension'],
            ])
            ->assert();

         // @ Stream multi-step entry in chunks and read all non-skipped entries byte-for-byte
         $streamed = '';
         $chunks = 0;
         $Zip->stream($entries[5], static function (string $chunk) use (&$streamed, &$chunks): void {
            $streamed .= $chunk;
            $chunks++;
         });
         yield new Assertion(description: 'stored, deflated, 0-byte, and multi-step deflated entries read back byte for byte')
            ->expect([
               $Zip->read($entries[0]) === $HTML,
               $Zip->read($entries[1]),
               $Zip->read($entries[2]),
               $Zip->read($entries[3]),
               $Zip->read($entries[4]),
               $streamed === $large,
               $chunks >= 16,
            ])
            ->to->be([true, 'wOF2-bytes', '{"ok":true}', '', '', true, true])
            ->assert();

         // # Skipped entry cannot be read unless allowlist includes it or is null
         $afterSnapshot = scandir($directory);
         yield new Assertion(description: 'streaming a skipped extension is refused, while custom or null allowlists permit it, with zero disk writes')
            ->expect([
               $reason(static fn () => $Zip->read($entries[6])),
               (new Zip($main, extensions: ['.MJS']))->read((new Zip($main, extensions: ['.MJS']))->list()[6]),
               (new Zip($main, extensions: null))->read((new Zip($main, extensions: null))->list()[6]),
               $beforeSnapshot === $afterSnapshot,
            ])
            ->to->be(['extension', 'export {}', 'export {}', true])
            ->assert();

         // # Re-reading the same entry twice within the byte cap
         $Twice = new Zip($archive([['path' => 'a.txt', 'data' => str_repeat('a', 600)]]), bytes: 1000);
         $once = $Twice->list();
         yield new Assertion(description: 'list() caches entries and a listed entry can be read twice within the byte cap')
            ->expect([
               $once === $Twice->list(),
               strlen($Twice->read($once[0])),
               strlen($Twice->read($once[0])),
            ])
            ->to->be([true, 600, 600])
            ->assert();

         // # Data descriptors (flag bit 3): both 16-byte (PK\x07\x08) and 12-byte signatureless forms
         $ddArchive = $archive([
            ['path' => 'dd16.txt', 'data' => 'descriptor-16-bytes', 'method' => 8, 'dataDescriptor' => '16'],
            ['path' => 'dd12.txt', 'data' => 'descriptor-12-bytes', 'method' => 8, 'dataDescriptor' => '12'],
         ]);
         $DdZip = new Zip($ddArchive);
         $ddEntries = $DdZip->list();
         yield new Assertion(description: 'data-descriptor entries (16-byte and 12-byte) stream using central-directory truth')
            ->expect([
               $DdZip->read($ddEntries[0]),
               $DdZip->read($ddEntries[1]),
            ])
            ->to->be(['descriptor-16-bytes', 'descriptor-12-bytes'])
            ->assert();

         // # EOCD comment containing a fake PK\x05\x06 signature, CD extra PK\x06\x07 at eocdOffset-20, matching 0x7075, Unix dir without slash, and disk symlink
         $spoofedComment = 'prefix-' . "PK\x05\x06" . str_repeat('A', 22) . '-suffix';
         $CommentZip = new Zip($archive([['path' => 'safe.txt', 'data' => 'real-content']], ['comment' => $spoofedComment]));
         $cdPk0607 = pack('vv', 0xBEEF, 20) . "PK\x06\x07" . str_repeat('X', 16);
         $Pk0607Zip = new Zip($archive([['path' => 'ok.txt', 'data' => 'not-zip64', 'centralExtra' => $cdPk0607]]));
         $upPayload = pack('CV', 1, crc32('match.txt') & 0xFFFFFFFF) . 'match.txt';
         $upExtra = pack('vv', 0x7075, strlen($upPayload)) . $upPayload;
         $UnicodeZip = new Zip($archive([['path' => 'match.txt', 'data' => 'utf8-ok', 'centralExtra' => $upExtra, 'localExtra' => $upExtra]]));
         $UnixDirZip = new Zip($archive([
            ['path' => 'unixdir', 'data' => '', 'method' => 0, 'creator' => 3, 'mode' => 0040755],
            ['path' => 'unixdir/a.txt', 'data' => 'inside', 'method' => 0],
         ]));
         $Creator16DirZip = new Zip($archive([
            ['path' => 'cr16dir', 'data' => '', 'method' => 0, 'creator' => 16, 'mode' => 0040755],
            ['path' => 'cr16dir/b.txt', 'data' => 'ok', 'method' => 0],
         ]));
         // Canonical deflated empty directories (Python zipfile default 2 B "\x03\x00" and level-0 5 B "\x01\x00\x00\xff\xff")
         $DeflatedDirZip = new Zip($archive([
            ['path' => 'sub2/', 'packed' => "\x03\x00", 'size' => 0, 'crc' => 0, 'method' => 8],
            ['path' => 'sub5/', 'packed' => "\x01\x00\x00\xff\xff", 'size' => 0, 'crc' => 0, 'method' => 8],
            ['path' => 'sub2/x.txt', 'data' => 'deflated-dir-ok', 'method' => 8],
         ]));
         $diskLink = "{$directory}/link.zip";
         symlink($main, $diskLink);
         $files[] = $diskLink;
         $LinkZip = new Zip($diskLink);
         yield new Assertion(description: 'fake EOCD in comment, CD PK\\x06\\x07 bytes, matching 0x7075 extra, Unix/creator-16 dirs, deflated empty dirs, and disk symlink all pass')
            ->expect([
               $CommentZip->read($CommentZip->list()[0]),
               $Pk0607Zip->read($Pk0607Zip->list()[0]),
               $UnicodeZip->read($UnicodeZip->list()[0]),
               array_column($UnixDirZip->list(), 'path'),
               array_column($Creator16DirZip->list(), 'path'),
               [array_column($DeflatedDirZip->list(), 'path'), $DeflatedDirZip->read($DeflatedDirZip->list()[0])],
               $LinkZip->read($LinkZip->list()[1]),
            ])
            ->to->be(['real-content', 'not-zip64', 'utf8-ok', ['unixdir/a.txt'], ['cr16dir/b.txt'], [['sub2/x.txt'], 'deflated-dir-ok'], 'wOF2-bytes'])
            ->assert();

         // # Constructor bounds validation (including non-string, whitespace, and control-char extensions)
         $ctorRejected = [];
         foreach ([
            'entries' => static fn () => new Zip($empty, entries: -1),
            'bytes' => static fn () => new Zip($empty, bytes: -1),
            'ratio' => static fn () => new Zip($empty, ratio: 0),
            'emptyExt' => static fn () => new Zip($empty, extensions: ['']),
            'dotExt' => static fn () => new Zip($empty, extensions: ['.']),
            'intExt' => static fn () => new Zip($empty, extensions: [123]),
            'spaceExt' => static fn () => new Zip($empty, extensions: ['   ']),
            'tabExt' => static fn () => new Zip($empty, extensions: ["\t"]),
            'paddedExt' => static fn () => new Zip($empty, extensions: [' txt ']),
            'nulExt' => static fn () => new Zip($empty, extensions: ["a\0b"]),
            'lfExt' => static fn () => new Zip($empty, extensions: ["a\nb"]),
            'delExt' => static fn () => new Zip($empty, extensions: ["a\x7fb"]),
         ] as $label => $Case) {
            try {
               $Case();
               $ctorRejected[$label] = 'accepted';
            }
            catch (InvalidArgumentException) {
               $ctorRejected[$label] = 'rejected';
            }
         }
         yield new Assertion(description: 'invalid constructor caps or extensions throw InvalidArgumentException')
            ->expect($ctorRejected)
            ->to->be([
               'entries' => 'rejected',
               'bytes' => 'rejected',
               'ratio' => 'rejected',
               'emptyExt' => 'rejected',
               'dotExt' => 'rejected',
               'intExt' => 'rejected',
               'spaceExt' => 'rejected',
               'tabExt' => 'rejected',
               'paddedExt' => 'rejected',
               'nulExt' => 'rejected',
               'lfExt' => 'rejected',
               'delExt' => 'rejected',
            ])
            ->assert();
      }
      finally {
         foreach ($files as $file) {
            @unlink($file);
         }
         @rmdir($directory);
      }
   })
);
