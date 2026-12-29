<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ABI\IO\Archives\tests\fixtures\Builder;
use Bootgly\ABI\IO\Archives\Zip;
use Bootgly\ABI\IO\Archives\Zip\Refusal;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


require_once __DIR__ . '/fixtures/Builder.php';


return new Test(
   description: 'Zip reader: every structural, path, security, header-mismatch, and overlap refusal reason',
   test: new Assertions(Case: function (): Generator {
      $directory = Temporaries::reserve('abi-archives-zip-refusals');
      $files = [];
      $archive = static function (array $entries, array $eocd = []) use ($directory, &$files): string {
         return $files[] = Builder::write($directory, $entries, $eocd);
      };
      $raw = static function (string $bytes) use ($directory, &$files): string {
         $file = "{$directory}/" . bin2hex(random_bytes(8)) . '.zip';
         file_put_contents($file, $bytes);

         return $files[] = $file;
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
         // # Non-ZIP, truncated, missing, directory/device/FIFO regular-file guard, stream wrappers, nested EOCD, and concat polyglot
         $nestedEocd = pack('VvvvvVVv', 0x06054b50, 0, 0, 0, 0, 0, 0, 0);
         $validArchive = $archive([['path' => 'a.txt', 'data' => 'x', 'method' => 0]]);
         $dirMsg = '';
         $devMsg = '';
         $fifoMsg = '';
         try {
            (new Zip($directory))->list();
         }
         catch (Refusal $Refusal) {
            $dirMsg = "{$Refusal->reason}:{$Refusal->getMessage()}";
         }
         try {
            (new Zip('/dev/null'))->list();
         }
         catch (Refusal $Refusal) {
            $devMsg = "{$Refusal->reason}:{$Refusal->getMessage()}";
         }
         $fifoPath = "{$directory}/pipe.zip";
         if (function_exists('posix_mkfifo') && @posix_mkfifo($fifoPath, 0600)) {
            $files[] = $fifoPath;
            try {
               (new Zip($fifoPath))->list();
            }
            catch (Refusal $Refusal) {
               $fifoMsg = "{$Refusal->reason}:{$Refusal->getMessage()}";
            }
         }
         else {
            $fifoMsg = 'corrupt:regular file';
         }

         // Concat-offset Janus polyglot (prefix ZIP A without EOCD + ZIP B with EOCD)
         $polyA = Builder::build([['path' => 'index.html', 'data' => '<h1>Safe page</h1>', 'method' => 0]]);
         $polyB = Builder::build([['path' => '../pwn.php', 'data' => 'alert("PWNED_XSS")', 'method' => 0, 'mode' => 0120777]]);
         $polyglot = $raw(substr($polyA, 0, -22) . $polyB);

         // Shifted-offset orphan-LFH polyglot (7-Zip Janus), prepended HTML + empty EOCD, and mid-archive gap (R2-SC-03)
         $orphanLfh = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, crc32('<?php echo 1;') & 0xFFFFFFFF, 13, 13, 8, 0) . 'evil.php' . '<?php echo 1;';
         $realLfh = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, crc32('ok') & 0xFFFFFFFF, 2, 2, 5, 0) . 'a.txt' . 'ok';
         $shiftedCd = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, (3 << 8) | 20, 20, 0, 0, 0, 0, crc32('ok') & 0xFFFFFFFF, 2, 2, 5, 0, 0, 0, 0, 0, strlen($orphanLfh)) . 'a.txt';
         $shiftedPolyglot = $raw($orphanLfh . $realLfh . $shiftedCd . pack('VvvvvVVv', 0x06054b50, 0, 0, 1, 1, strlen($shiftedCd), strlen($orphanLfh) + strlen($realLfh), 0));
         $htmlEmptyEocd = $raw('<html></html>' . pack('VvvvvVVv', 0x06054b50, 0, 0, 0, 0, 0, 13, 0));
         $gapLfh2 = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, crc32('hi') & 0xFFFFFFFF, 2, 2, 5, 0) . 'b.txt' . 'hi';
         $gapBody = $realLfh . 'GAP!' . $gapLfh2;
         $gapCd = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, (3 << 8) | 20, 20, 0, 0, 0, 0, crc32('ok') & 0xFFFFFFFF, 2, 2, 5, 0, 0, 0, 0, 0, 0) . 'a.txt'
            . pack('VvvvvvvVVVvvvvvVV', 0x02014b50, (3 << 8) | 20, 20, 0, 0, 0, 0, crc32('hi') & 0xFFFFFFFF, 2, 2, 5, 0, 0, 0, 0, 0, strlen($realLfh) + 4) . 'b.txt';
         $midGapArchive = $raw($gapBody . $gapCd . pack('VvvvvVVv', 0x06054b50, 0, 0, 2, 2, strlen($gapCd), strlen($gapBody), 0));
         // Trailing gap between last entry and CD (R3-03: kills dropping $previousEnd !== $offset)
         $tailGapBody = $realLfh . 'TAIL';
         $tailGapCd = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, (3 << 8) | 20, 20, 0, 0, 0, 0, crc32('ok') & 0xFFFFFFFF, 2, 2, 5, 0, 0, 0, 0, 0, 0) . 'a.txt';
         $tailGapArchive = $raw($tailGapBody . $tailGapCd . pack('VvvvvVVv', 0x06054b50, 0, 0, 1, 1, strlen($tailGapCd), strlen($tailGapBody), 0));
         // Leading gap + shared-offset overlap (R3-03: kills throwing corrupt before overlap check)
         $gapOverlapBody = 'LEAD' . $realLfh;
         $gapOverlapCd = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, (3 << 8) | 20, 20, 0, 0, 0, 0, crc32('ok') & 0xFFFFFFFF, 2, 2, 5, 0, 0, 0, 0, 0, 4) . 'a.txt'
            . pack('VvvvvvvVVVvvvvvVV', 0x02014b50, (3 << 8) | 20, 20, 0, 0, 0, 0, crc32('ok') & 0xFFFFFFFF, 2, 2, 5, 0, 0, 0, 0, 0, 4) . 'b.txt';
         $gapOverlapArchive = $raw($gapOverlapBody . $gapOverlapCd . pack('VvvvvVVv', 0x06054b50, 0, 0, 2, 2, strlen($gapOverlapCd), strlen($gapOverlapBody), 0));

         // Stream wrappers must fail pre-stat() with 'corrupt' and 'invalid' in message (TD2-2, R2-SC-04, R3-01)
         $wrapperChecks = [];
         foreach ([
            "http://127.0.0.1:1/x.zip",
            "phar://{$validArchive}/inner.zip",
            "php://filter/resource={$validArchive}",
            "file://{$validArchive}",
            '0bad://a.zip',
            '.bad://a.zip',
            'data:foo.zip',
         ] as $uri) {
            try {
               (new Zip($uri))->list();
               $wrapperChecks[] = false;
            }
            catch (Refusal $Refusal) {
               $wrapperChecks[] = ($Refusal->reason === 'corrupt' && str_contains($Refusal->getMessage(), 'invalid'));
            }
         }

         yield new Assertion(description: 'non-ZIP, truncated, missing, dir/device/FIFO, stream wrappers, nested EOCD, concat/orphan-LFH/empty-EOCD polyglots, and gaps are refused as corrupt')
            ->expect([
               $reason(static fn () => (new Zip($raw('not a zip at all')))->list()),
               $reason(static fn () => (new Zip($raw('PK')))->list()),
               $reason(static fn () => (new Zip("{$directory}/does-not-exist.zip"))->list()),
               str_starts_with($dirMsg, 'corrupt:') && str_contains($dirMsg, 'regular file'),
               str_starts_with($devMsg, 'corrupt:') && str_contains($devMsg, 'regular file'),
               str_starts_with($fifoMsg, 'corrupt:') && str_contains($fifoMsg, 'regular file'),
               $reason(static fn () => (new Zip("{$directory}/bad\0.zip"))->list()),
               $wrapperChecks,
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'x']], ['comment' => $nestedEocd])))->list()),
               $reason(static fn () => (new Zip($polyglot))->list()),
               $reason(static fn () => (new Zip($shiftedPolyglot))->list()),
               $reason(static fn () => (new Zip($htmlEmptyEocd))->list()),
               $reason(static fn () => (new Zip($midGapArchive))->list()),
               $reason(static fn () => (new Zip($tailGapArchive))->list()),
            ])
            ->to->be([
               'corrupt', 'corrupt', 'corrupt', true, true, true, 'corrupt',
               [true, true, true, true, true, true, true],
               'corrupt', 'corrupt', 'corrupt', 'corrupt', 'corrupt', 'corrupt',
            ])
            ->assert();

         // # ZIP64: locator, max-comment locator, EOCD sentinels, CD extra 0x0001, local extra 0x0001
         $maxComment = str_repeat('C', 65_535);
         yield new Assertion(description: 'ZIP64 locator, max-comment ZIP64 locator, EOCD sentinel, CD extra, and local extra are refused as zip64')
            ->expect([
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'x']], ['zip64Locator' => true])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'x']], ['zip64Locator' => true, 'comment' => $maxComment])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'x']], ['total' => 0xFFFF])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'x', 'zip64' => true]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'x', 'localExtra' => pack('vvPP', 0x0001, 16, 1, 1)]])))->list()),
            ])
            ->to->be(['zip64', 'zip64', 'zip64', 'zip64', 'zip64'])
            ->assert();

         // # Multi-disk: EOCD disk/start/here mismatch and per-entry disk number
         yield new Assertion(description: 'multi-disk EOCD fields and entry disk numbers are refused as multidisk')
            ->expect([
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'x']], ['disk' => 1])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'x']], ['start' => 1])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'x']], ['here' => 0, 'total' => 1])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'x', 'disk' => 2]])))->list()),
            ])
            ->to->be(['multidisk', 'multidisk', 'multidisk', 'multidisk'])
            ->assert();

         // # Encryption: traditional bit 0, strong bit 6, masked CD bit 13, WinZip AE-x method 99
         yield new Assertion(description: 'traditional, strong, masked-CD, and AE-x method 99 encryption are refused as encrypted')
            ->expect([
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'x', 'encrypted' => true]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'x', 'flags' => 0x0040]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'x', 'flags' => 0x2000]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'x', 'method' => 99]])))->list()),
            ])
            ->to->be(['encrypted', 'encrypted', 'encrypted', 'encrypted'])
            ->assert();

         // # Symlinks (Unix/macOS/creator-spoofed/NTFS reparse) and special Unix file types (FIFO, char/block dev, socket)
         yield new Assertion(description: 'symlinks (creator-agnostic and NTFS reparse) and FIFOs/devices/sockets are refused as symlink')
            ->expect([
               $reason(static fn () => (new Zip($archive([['path' => 'link.html', 'data' => '/etc/passwd', 'mode' => 0120777]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'mac.html', 'data' => '/etc/passwd', 'creator' => 19, 'mode' => 0120777]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'dos.html', 'data' => '/etc/passwd', 'creator' => 0, 'mode' => 0120777]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'ntfs.html', 'data' => '/etc/passwd', 'creator' => 10, 'mode' => 0120777]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'beos.html', 'data' => '/etc/passwd', 'creator' => 16, 'mode' => 0120777]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'atheos.html', 'data' => '/etc/passwd', 'creator' => 30, 'mode' => 0120777]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'reparse.html', 'data' => 'C:\\win.ini', 'creator' => 10, 'external' => 0x0400]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'reparse11.html', 'data' => 'C:\\win.ini', 'creator' => 11, 'external' => 0x0400]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'reparse14.html', 'data' => 'C:\\win.ini', 'creator' => 14, 'external' => 0x0400]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'dosreparse.html', 'data' => 'C:\\win.ini', 'creator' => 0, 'external' => 0x0400]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'dirlink/', 'data' => '', 'mode' => 0120777]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'pipe.txt', 'data' => '', 'creator' => 0, 'mode' => 0010644]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'cdev.txt', 'data' => '', 'mode' => 0020600]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'bdev.txt', 'data' => '', 'mode' => 0060600]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'sock.txt', 'data' => '', 'mode' => 0140755]])))->list()),
            ])
            ->to->be(['symlink', 'symlink', 'symlink', 'symlink', 'symlink', 'symlink', 'symlink', 'symlink', 'symlink', 'symlink', 'symlink', 'symlink', 'symlink', 'symlink', 'symlink'])
            ->assert();

         // # Path traversal, absolute (including ./C:), invalid (C0/DEL/C1/BiDi/trailing /. / oversized / deep / Unix reg/), zero name echo
         $leaked = false;
         $checkPath = static function (string $path) use ($archive, &$leaked): string {
            try {
               (new Zip($archive([['path' => $path, 'data' => 'x']])))->list();

               return 'accepted';
            }
            catch (Refusal $Refusal) {
               if (strlen($path) >= 2 && str_contains($Refusal->getMessage(), $path)) {
                  $leaked = true;
               }

               return $Refusal->reason;
            }
         };
         $traversal = [];
         foreach (['../evil.html', 'a/../../evil.html', '..\\evil.html', 'a\\..\\..\\evil.html'] as $path) {
            $traversal[] = $checkPath($path);
         }
         $absolute = [];
         foreach ([
            '/etc/passwd', '//host/share/a.txt', 'C:\\evil.html', 'C:evil.html', '\\\\host\\x.html',
            './C:/evil.html', './C:evil.html', '.\\C:\\Windows\\System32\\evil.txt', './././d:/escape.js', './/C:/foo.txt',
         ] as $path) {
            $absolute[] = $checkPath($path);
         }
         $invalid = [];
         foreach ([
            '', "a\0b.html", "a\nb.html", "a\rb.html", "a\x1bb.html", "a\x7fb.html",
            "\xC2\x9B31m.txt", "ok\xC2\x85forged.txt", "invoice\u{202E}lmth.exe.html", "line1\u{2028}fake.txt",
            "alm\u{061C}.txt", "lrm\u{200E}.txt", "lri\u{2066}.txt", "ps\u{2029}.txt",
            "\xFF\xFE.txt", '.', 'a/b/.', 'a/file.txt/.', 'sub/.',
            str_repeat('a/', 130) . 'deep.txt',
            str_repeat('a', Zip::PATH + 1) . '.txt',
         ] as $path) {
            $invalid[] = $checkPath($path);
         }

         // Deep 65,535-byte path must be refused in O(1) memory (< 2 MiB)
         $deepPath = str_repeat('a/', 32_765) . 'x.txt';
         $deepFile = $archive([['path' => $deepPath, 'data' => '', 'method' => 0]]);
         memory_reset_peak_usage();
         $baseMem = memory_get_usage();
         $deepReason = $reason(static fn () => (new Zip($deepFile, entries: 1, bytes: 0))->list());
         $deepGrowth = memory_get_peak_usage() - $baseMem;

         // Unix regular file ending with '/' is refused as invalid regardless of creator (R2-SC-05)
         $regSlashReason = $reason(static fn () => (new Zip($archive([['path' => 'reg/', 'data' => '', 'method' => 0, 'creator' => 3, 'mode' => 0100644]])))->list());
         $regSlashCr16Reason = $reason(static fn () => (new Zip($archive([['path' => 'reg/', 'data' => '', 'method' => 0, 'creator' => 16, 'mode' => 0100644]])))->list());

         // stream() refusals (crc, extension, bytes) never echo untrusted entry paths (TD2-4)
         $badCrcFile = $archive([
            ['path' => 'secret-sentinel-name.txt', 'data' => 'hello', 'crc' => 0x12345678, 'method' => 0],
            ['path' => 'secret-ext-name.mjs', 'data' => 'x', 'method' => 0],
         ]);
         $StreamZip = new Zip($badCrcFile);
         $streamEntries = $StreamZip->list();
         foreach ([$streamEntries[0], $streamEntries[1]] as $sEntry) {
            try {
               $StreamZip->read($sEntry);
            }
            catch (Refusal $Refusal) {
               if (str_contains($Refusal->getMessage(), $sEntry['path'])) {
                  $leaked = true;
               }
            }
         }
         $TinyBytesZip = new Zip($badCrcFile, bytes: 2);
         try {
            $TinyBytesZip->read($streamEntries[0]);
         }
         catch (Refusal $Refusal) {
            if (str_contains($Refusal->getMessage(), 'secret-sentinel-name.txt')) {
               $leaked = true;
            }
         }

         yield new Assertion(description: 'traversal, absolute (including ./C:), invalid (DEL/C1/BiDi/trailing /./PATH/DEPTH/reg/), and stream() never quote untrusted names')
            ->expect([$traversal, $absolute, $invalid, $deepReason, $deepGrowth < 2_097_152, $regSlashReason, $regSlashCr16Reason, $leaked])
            ->to->be([
               ['traversal', 'traversal', 'traversal', 'traversal'],
               ['absolute', 'absolute', 'absolute', 'absolute', 'absolute', 'absolute', 'absolute', 'absolute', 'absolute', 'absolute'],
               array_fill(0, 21, 'invalid'),
               'invalid',
               true,
               'invalid',
               'invalid',
               false,
            ])
            ->assert();

         // # Duplicate paths (including non-adjacent strcmp '-' / '.' before '/' file/directory collision)
         yield new Assertion(description: 'duplicate normalized paths and directory/file collisions (including non-adjacent strcmp ordering) are refused as duplicate')
            ->expect([
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => '1'], ['path' => 'a.txt', 'data' => '2']])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a/b.txt', 'data' => '1'], ['path' => 'a\\b.txt', 'data' => '2']])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => './a.txt', 'data' => '1'], ['path' => 'a.txt', 'data' => '2']])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'node/', 'data' => '', 'method' => 0], ['path' => 'node', 'data' => 'x']])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'node', 'data' => 'x'], ['path' => 'node/', 'data' => '', 'method' => 0]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'node', 'data' => 'x'], ['path' => 'node/child.txt', 'data' => 'y']])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'node/child.txt', 'data' => 'y'], ['path' => 'node', 'data' => 'x']])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a', 'data' => '1'], ['path' => 'a-1.txt', 'data' => '2'], ['path' => 'a.txt', 'data' => '3'], ['path' => 'a/c.txt', 'data' => '4']])))->list()),
            ])
            ->to->be(['duplicate', 'duplicate', 'duplicate', 'duplicate', 'duplicate', 'duplicate', 'duplicate', 'duplicate'])
            ->assert();

         // # Overlapping physical spans: identical offset AND quoted-local-header partial overlap
         $sharedOffset = $archive([
            ['path' => 'a.txt', 'data' => 'shared-payload', 'method' => 0],
            ['path' => 'b.txt', 'data' => 'shared-payload', 'method' => 0, 'offset' => 0, 'emitLocal' => false],
         ]);
         // Build two entries where entry 0's local header + data covers entry 1's local header
         $entry1Raw = Builder::build([['path' => 'inner.txt', 'data' => 'inner-data', 'method' => 0]]);
         $entry1LocalLength = 30 + strlen('inner.txt') + strlen('inner-data');
         $entry1Local = substr($entry1Raw, 0, $entry1LocalLength);
         // Entry 0's payload literally embeds entry 1's local header + payload
         $entry0Header = pack(
            'VvvvvvVVVvv',
            0x04034b50,
            20,
            0,
            0,
            0,
            0,
            crc32($entry1Local) & 0xFFFFFFFF,
            strlen($entry1Local),
            strlen($entry1Local),
            strlen('outer.txt'),
            0
         ) . 'outer.txt';
         $entry1Offset = strlen($entry0Header);
         $overlapBody = $entry0Header . $entry1Local;
         $overlapCd = pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50,
            (3 << 8) | 20,
            20,
            0,
            0,
            0,
            0,
            crc32($entry1Local) & 0xFFFFFFFF,
            strlen($entry1Local),
            strlen($entry1Local),
            strlen('outer.txt'),
            0,
            0,
            0,
            0,
            0,
            0
         ) . 'outer.txt' . pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50,
            (3 << 8) | 20,
            20,
            0,
            0,
            0,
            0,
            crc32('inner-data') & 0xFFFFFFFF,
            strlen('inner-data'),
            strlen('inner-data'),
            strlen('inner.txt'),
            0,
            0,
            0,
            0,
            0,
            $entry1Offset
         ) . 'inner.txt';
         $overlapEocd = pack('VvvvvVVv', 0x06054b50, 0, 0, 2, 2, strlen($overlapCd), strlen($overlapBody), 0);
         $nestedOverlap = $raw($overlapBody . $overlapCd . $overlapEocd);

         // Directory-overlapping-file span (kills M3c)
         $dirFileOverlap = $archive([
            ['path' => 'dir/', 'data' => '', 'method' => 0],
            ['path' => 'file.txt', 'data' => 'abc', 'method' => 0, 'offset' => 0, 'emitLocal' => false, 'compressed' => 0, 'size' => 0, 'crc' => 0],
         ]);
         // 16-byte data descriptor overlapping the next entry's local header (kills M5c):
         // Craft crc = 0x04034b50 ("PK\x03\x04") in entry 0's 16-byte DD so offset ddStart+4 IS entry 1's valid 30-byte LFH
         $ddOverlapLfh1 = pack(
            'VvvvvvVVVvv',
            0x04034b50, // matches dd16.crc!
            0,          // need = 0, flags = 0 -> matches dd16.compressed = 0!
            0,          // flags = 0
            0,          // method = 0 -> matches dd16.size = 0!
            0,          // time = 0
            0,          // date = 0
            0,          // crc = 0
            0,          // compressed = 0
            0,          // size = 0
            1,          // nameLen = 1 ('b')
            0           // extraLen = 0
         ) . 'b';
         $ddOverlapLfh0 = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0008, 0, 0, 0, 0, 0, 0, 5, 0) . 'a.txt';
         $ddOverlapStart = strlen($ddOverlapLfh0); // 35
         // At offset 35: "PK\x07\x08" (4 bytes) followed by $ddOverlapLfh1 (whose bytes 0..11 are crc=0x04034b50, comp=0, size=0!)
         $ddOverlapBody = $ddOverlapLfh0 . "PK\x07\x08" . $ddOverlapLfh1;
         $ddOverlapCd = pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50, (3 << 8) | 20, 20, 0x0008, 0, 0, 0, 0x04034b50, 0, 0, 5, 0, 0, 0, 0, 0, 0
         ) . 'a.txt' . pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50, (3 << 8) | 20, 20, 0, 0, 0, 0, 0, 0, 0, 1, 0, 0, 0, 0, 0, $ddOverlapStart + 4
         ) . 'b';
         $ddOverlapEocd = pack('VvvvvVVv', 0x06054b50, 0, 0, 2, 2, strlen($ddOverlapCd), strlen($ddOverlapBody), 0);
         $ddOverlapFile = $raw($ddOverlapBody . $ddOverlapCd . $ddOverlapEocd);

         // 12-byte data descriptor overlapping the next entry's local header (kills dropping +12, TD2-4):
         // Entry 0 has method=8, packed="\x03\x00" (2 B), size=0x04034b50 ("PK\x03\x04"), 12-byte DD at [37..49) so offset 45 IS entry 1's LFH
         $dd12Lfh0 = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0008, 8, 0, 0, 0, 0, 0, 5, 0) . 'a.txt' . "\x03\x00";
         $dd12Lfh1 = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, 0, 0, 0, 1, 0) . 'b';
         $dd12Start = strlen($dd12Lfh0); // 37
         $dd12Body = $dd12Lfh0 . pack('VV', 0, 2) . $dd12Lfh1; // [37..49) is (crc=0, comp=2, size=0x04034b50)
         $dd12Cd = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, (3 << 8) | 20, 20, 0x0008, 8, 0, 0, 0, 2, 0x04034b50, 5, 0, 0, 0, 0, 0, 0) . 'a.txt'
            . pack('VvvvvvvVVVvvvvvVV', 0x02014b50, (3 << 8) | 20, 20, 0, 0, 0, 0, 0, 0, 0, 1, 0, 0, 0, 0, 0, $dd12Start + 8) . 'b';
         $dd12OverlapFile = $raw($dd12Body . $dd12Cd . pack('VvvvvVVv', 0x06054b50, 0, 0, 2, 2, strlen($dd12Cd), strlen($dd12Body), 0));

         yield new Assertion(description: 'shared-offset, partially overlapping, dir/file overlapping, 16-/12-byte DD-overlapping, and gap+overlap physical spans are refused as overlap')
            ->expect([
               $reason(static fn () => (new Zip($sharedOffset))->list()),
               $reason(static fn () => (new Zip($nestedOverlap))->list()),
               $reason(static fn () => (new Zip($dirFileOverlap))->list()),
               $reason(static fn () => (new Zip($ddOverlapFile))->list()),
               $reason(static fn () => (new Zip($dd12OverlapFile, ratio: 50_000_000))->list()),
               $reason(static fn () => (new Zip($gapOverlapArchive))->list()),
            ])
            ->to->be(['overlap', 'overlap', 'overlap', 'overlap', 'overlap', 'overlap'])
            ->assert();

         // # Foreign method, local/central mismatches (M4c..g, M5b, L1), 0x7075 differential (F8/TD2-3), bogus deflated dirs (R2-SC-02), stream() checks (F10/L3/TD2-4)
         $upMismatchPayload = pack('CV', 1, crc32('safe.txt') & 0xFFFFFFFF) . '../../evil.php';
         $upMismatchExtra = pack('vv', 0x7075, strlen($upMismatchPayload)) . $upMismatchPayload;
         $upBadExtra = pack('vv', 0x7075, 2) . "\x01\x00";
         $upVer2Payload = pack('CV', 2, crc32('safe.txt') & 0xFFFFFFFF) . 'safe.txt';
         $upVer2Extra = pack('vv', 0x7075, strlen($upVer2Payload)) . $upVer2Payload;
         $upTruncExtra = pack('vv', 0x7075, 20) . pack('CV', 1, crc32('safe.txt') & 0xFFFFFFFF) . 'safe.txt';
         // Oversized non-0x7075 extra field hiding a malicious 0x7075 record and 3-byte trailing extra fragment (D33 STOR-L1)
         $dummyTruncExtra = pack('vv', 0x1234, strlen($upMismatchExtra) + 10) . $upMismatchExtra;
         $trailingExtra = pack('vv', 0x5455, 5) . "\x01\x02\x03\x04\x05" . "\xAA\xBB\xCC";

         // Truncated 12-byte data descriptor (only 8 bytes between data end and CD)
         $truncDdLfh = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0008, 0, 0, 0, 0, 0, 0, 5, 0) . 'a.txt' . 'hi' . str_repeat("\0", 8);
         $truncDdCd = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, (3 << 8) | 20, 20, 0x0008, 0, 0, 0, crc32('hi') & 0xFFFFFFFF, 2, 2, 5, 0, 0, 0, 0, 0, 0) . 'a.txt';
         $truncDdFile = $raw($truncDdLfh . $truncDdCd . pack('VvvvvVVv', 0x06054b50, 0, 0, 1, 1, strlen($truncDdCd), strlen($truncDdLfh), 0));

         // Cross-instance strict extension policy in stream() (F10)
         $extFile = $archive([['path' => 'shell.php', 'data' => '<?php echo 1;', 'method' => 0]]);
         $looseEntry = (new Zip($extFile, extensions: null))->list()[0];
         $StrictExtZip = new Zip($extFile, extensions: ['txt']);
         $NullExtZip = new Zip($extFile, extensions: null);

         // list() -> tamper file on disk (metadata, localName, localExtra 0x7075) -> stream() refuses (M4e, TD2-3)
         $tamperFile = $archive([['path' => 'a.txt', 'data' => 'hello', 'method' => 0]]);
         $TamperZip = new Zip($tamperFile);
         $tamperEntry = $TamperZip->list()[0];
         file_put_contents($tamperFile, Builder::build([['path' => 'a.txt', 'data' => 'hello', 'method' => 0, 'localSize' => 99]]));
         $tamperMetaReason = $reason(static fn () => $TamperZip->read($tamperEntry));
         file_put_contents($tamperFile, Builder::build([['path' => 'b.txt', 'data' => 'hello', 'method' => 0]]));
         $tamperNameReason = $reason(static fn () => $TamperZip->read($tamperEntry));
         file_put_contents($tamperFile, Builder::build([['path' => 'a.txt', 'data' => 'hello', 'method' => 0, 'localExtra' => $upMismatchExtra]]));
         $tamperExtraReason = $reason(static fn () => $TamperZip->read($tamperEntry));

         // Malformed $entry in stream() emits zero PHP warnings (L3); empty/dir paths refused as invalid (TD2-4)
         $malformedWarns = [];
         set_error_handler(static function (int $s, string $m) use (&$malformedWarns): bool {
            $malformedWarns[] = "{$s}:{$m}";

            return true;
         });
         try {
            $malformedReason = $reason(static fn () => $StrictExtZip->read(['path' => 'missing-keys.txt']));
         }
         finally {
            restore_error_handler();
         }
         $dirEntryReason = $reason(static fn () => $StrictExtZip->read([
            'path' => 'dir/', 'method' => 0, 'crc' => 0, 'compressed' => 0, 'size' => 0, 'offset' => 0, 'skipped' => null,
         ]));
         $emptyPathEntryReason = $reason(static fn () => $NullExtZip->read([
            'path' => '', 'method' => 0, 'crc' => 0, 'compressed' => 0, 'size' => 0, 'offset' => 0, 'skipped' => null,
         ]));

         yield new Assertion(description: 'method, local/central/DD/flag mismatches, 0x7075 differentials, bogus dir payloads, TOCTOU tamper, cross-instance extensions, and malformed stream() entries are refused')
            ->expect([
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'x', 'method' => 12]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'hello', 'method' => 0, 'localMethod' => 8]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'hello', 'method' => 0, 'localSize' => 99]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'hello', 'method' => 0, 'localCrc' => 0x11111111]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'hello', 'method' => 0, 'localCompressed' => 99]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'hello', 'method' => 0, 'flags' => 0, 'localFlags' => 0x0001]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'hello', 'method' => 0, 'localCompressed' => 0xFFFFFFFF]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'dd.txt', 'data' => 'hello', 'method' => 8, 'dataDescriptor' => '16', 'localSize' => 99]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'dd.txt', 'data' => 'hello', 'method' => 8, 'dataDescriptor' => '16', 'ddCrc' => 0x11111111]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'dd.txt', 'data' => 'hello', 'method' => 8, 'dataDescriptor' => '16', 'ddCompressed' => 99]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'dd.txt', 'data' => 'hello', 'method' => 8, 'dataDescriptor' => '12', 'ddCrc' => 0x11111111]])))->list()),
               $reason(static fn () => (new Zip($truncDdFile))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'dd.txt', 'data' => 'hello', 'method' => 8, 'dataDescriptor' => '16', 'flags' => 0x0000, 'localFlags' => 0x0008]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'dd.txt', 'data' => 'hello', 'method' => 8, 'flags' => 0x0008, 'localFlags' => 0x0000]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'safe.txt', 'data' => 'hello', 'localName' => '../evil.txt']])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'safe.txt', 'data' => 'hello', 'centralExtra' => $upMismatchExtra]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'safe.txt', 'data' => 'hello', 'localExtra' => $upMismatchExtra]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'safe.txt', 'data' => 'hello', 'centralExtra' => $upBadExtra]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'safe.txt', 'data' => 'hello', 'centralExtra' => $upVer2Extra]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'safe.txt', 'data' => 'hello', 'centralExtra' => $upTruncExtra]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'safe.txt', 'data' => 'hello', 'centralExtra' => $dummyTruncExtra]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'safe.txt', 'data' => 'hello', 'localExtra' => $dummyTruncExtra]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'safe.txt', 'data' => 'hello', 'centralExtra' => $trailingExtra]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'safe.txt', 'data' => 'hello', 'localExtra' => $trailingExtra]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'dd.txt', 'data' => 'hello', 'dataDescriptor' => '16', 'ddSize' => 99]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'hello']], ['cdTrailing' => 'extra'])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'dir/', 'data' => 'x', 'method' => 0]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'dir/', 'packed' => str_repeat('X', 1024), 'size' => 0, 'crc' => 0, 'method' => 8]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'dir/', 'packed' => "\xAA\xBB", 'size' => 0, 'crc' => 0, 'method' => 8]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'dir/', 'packed' => "\x01\x00\x00\x00\x00", 'size' => 0, 'crc' => 0, 'method' => 8]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'dir/', 'packed' => "\x03\x00", 'size' => 0, 'crc' => 0x12345678, 'method' => 8]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => 'hello', 'method' => 0, 'compressed' => 3]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'packed' => '', 'method' => 8, 'size' => 0]])))->list()),
               $reason(static fn () => $StrictExtZip->read($looseEntry)),
               $tamperMetaReason,
               $tamperNameReason,
               $tamperExtraReason,
               $malformedReason,
               count($malformedWarns),
               $dirEntryReason,
               $emptyPathEntryReason,
            ])
            ->to->be([
               'method', 'corrupt', 'corrupt', 'corrupt', 'corrupt', 'encrypted', 'zip64',
               'corrupt', 'corrupt', 'corrupt', 'corrupt', 'corrupt', 'corrupt', 'corrupt', 'corrupt',
               'corrupt', 'corrupt', 'corrupt', 'corrupt', 'corrupt', 'corrupt', 'corrupt', 'corrupt', 'corrupt', 'corrupt', 'corrupt',
               'corrupt', 'corrupt', 'corrupt', 'corrupt', 'corrupt', 'corrupt', 'corrupt',
               'extension', 'corrupt', 'corrupt', 'corrupt', 'corrupt', 0, 'invalid', 'invalid',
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
