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
   description: 'Zip reader: caps, bounded-step zip-bomb defense, CRC/deflate stream validation, and deterministic fuzz pass',
   test: new Assertions(Case: function (): Generator {
      $directory = Temporaries::reserve('abi-archives-zip-bombs');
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
         // # Caps: entries, declared ratio (above SMALL vs at/below SMALL), aggregate bytes
         $many = [];
         for ($i = 0; $i < 4; $i++) {
            $many[] = ['path' => "f{$i}.txt", 'data' => "{$i}"];
         }
         $zeros = str_repeat("\0", 2_097_152);
         yield new Assertion(description: 'entry cap, declared >200:1 ratio, and total byte cap are refused; entries <= SMALL pass ratio check')
            ->expect([
               $reason(static fn () => (new Zip($archive($many), entries: 3))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'bomb.txt', 'data' => $zeros]])))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'a.txt', 'data' => str_repeat('a', 600)], ['path' => 'b.txt', 'data' => str_repeat('b', 600)]]), bytes: 1000))->list()),
               $reason(static fn () => (new Zip($archive([['path' => 'small.txt', 'data' => str_repeat("\0", 60_000)]])))->list()),
            ])
            ->to->be(['entries', 'ratio', 'bytes', 'accepted'])
            ->assert();

         // # Multi-entry SMALL (64 KiB) split-bomb caught by aggregate ratio cap (F3)
         $smallZeros = str_repeat("\0", Zip::SMALL);
         $smallPacked = (string) gzdeflate($smallZeros, 9);
         $smallCrc = crc32($smallZeros) & 0xFFFFFFFF;
         $splitBomb = [];
         for ($i = 0; $i < 20; $i++) {
            $splitBomb[] = [
               'path' => sprintf('s/%03d.txt', $i),
               'packed' => $smallPacked,
               'crc' => $smallCrc,
               'compressed' => strlen($smallPacked),
               'size' => Zip::SMALL,
               'method' => 8,
            ];
         }
         yield new Assertion(description: 'multi-entry SMALL split-bombs exceeding aggregate ratio are refused as ratio')
            ->expect([
               $reason(static fn () => (new Zip($archive($splitBomb)))->list()),
               $reason(static fn () => (new Zip($archive(array_slice($splitBomb, 0, 10)), ratio: 10))->list()),
            ])
            ->to->be(['ratio', 'ratio'])
            ->assert();

         // # Order-independence of aggregate ratio (R2-SC-01): alphabetical bundle with small compressible assets before large stored media passes
         $alphaBundle = $archive([
            ['path' => 'a.json', 'packed' => $smallPacked, 'crc' => $smallCrc, 'compressed' => strlen($smallPacked), 'size' => Zip::SMALL, 'method' => 8],
            ['path' => 'b.json', 'packed' => $smallPacked, 'crc' => $smallCrc, 'compressed' => strlen($smallPacked), 'size' => Zip::SMALL, 'method' => 8],
            ['path' => 'media/video.mp4', 'data' => str_repeat('MP4!', 1_250_000), 'method' => 0],
         ]);
         yield new Assertion(description: 'aggregate ratio is evaluated across the full archive so alphabetical small compressible entries before stored media pass under both default 200 and 10')
            ->expect([
               count((new Zip($alphaBundle))->list()),
               count((new Zip($alphaBundle, ratio: 10))->list()),
            ])
            ->to->be([3, 3])
            ->assert();

         // # Direct stream() ratio enforcement under a tighter ratio cap (asserts 0 bytes sunk)
         $ratioFile = $archive([['path' => 'compressible.txt', 'data' => str_repeat('A', 200_000), 'method' => 8]]);
         $LooseZip = new Zip($ratioFile, ratio: 2_000);
         $ratioEntry = $LooseZip->list()[0];
         $StrictZip = new Zip($ratioFile, ratio: 50);
         $ratioSunk = 0;
         $ratioStreamReason = $reason(static function () use ($StrictZip, $ratioEntry, &$ratioSunk): void {
            $StrictZip->stream($ratioEntry, static function (string $chunk) use (&$ratioSunk): void {
               $ratioSunk += strlen($chunk);
            });
         });
         yield new Assertion(description: 'direct stream() under a tighter ratio cap refuses with ratio and sinks 0 bytes')
            ->expect([$ratioStreamReason, $ratioSunk])
            ->to->be(['ratio', 0])
            ->assert();

         // # Lying-size bomb (declares 100 bytes, inflates to 2 MiB): caught while inflating
         $Liar = new Zip($archive([['path' => 'liar.txt', 'data' => $zeros, 'size' => 100]]));
         $sunk = 0;
         $lie = $reason(static function () use ($Liar, &$sunk): void {
            $Liar->stream($Liar->list()[0], static function (string $chunk) use (&$sunk): void {
               $sunk += strlen($chunk);
            });
         });
         yield new Assertion(description: 'an entry inflating past its declared size is refused before 100 bytes reach the sink')
            ->expect([$lie, $sunk <= 100])
            ->to->be(['bytes', true])
            ->assert();

         // # 64 MiB deflated bomb declaring 1000 bytes: stopped after first 4096-byte step, 0 sunk, < 16 MiB memory
         $Deflate = deflate_init(ZLIB_ENCODING_RAW, ['level' => 9]);
         $packed = '';
         $block = str_repeat("\0", 1_048_576);
         for ($i = 0; $i < 64; $i++) {
            $packed .= (string) deflate_add($Deflate, $block, ZLIB_NO_FLUSH);
         }
         $packed .= (string) deflate_add($Deflate, '', ZLIB_FINISH);
         unset($block);

         $Bomb = new Zip($archive([['path' => 'bomb.txt', 'packed' => $packed, 'crc' => 0, 'size' => 1000]]));
         $listed = $Bomb->list()[0];
         $sunk = 0;
         memory_reset_peak_usage();
         $base = memory_get_usage();
         $bomb = $reason(static function () use ($Bomb, $listed, &$sunk): void {
            $Bomb->stream($listed, static function (string $chunk) use (&$sunk): void {
               $sunk += strlen($chunk);
            });
         });
         $grown = memory_get_peak_usage() - $base;
         yield new Assertion(description: 'a 64 MiB deflated bomb declaring 1000 bytes is stopped after one bounded step: 0 bytes sunk, < 16 MiB peak growth')
            ->expect([$listed['compressed'] > 60_000, $bomb, $sunk, $grown < 16_777_216])
            ->to->be([true, 'bytes', 0, true])
            ->assert();

         // # Central directory over DIRECTORY (32 MiB) or entry-count upper bound: refused unread
         $makeSparseCd = static function (int $count, int $size) use ($directory, &$files): string {
            $file = "{$directory}/" . bin2hex(random_bytes(8)) . '.zip';
            $Handle = fopen($file, 'wb');
            if ($Handle !== false) {
               ftruncate($Handle, $size);
               fseek($Handle, $size);
               fwrite($Handle, pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, $size, 0, 0));
               fclose($Handle);
            }

            return $files[] = $file;
         };
         $Huge = new Zip($makeSparseCd(20_000, 40 * 1_048_576));
         memory_reset_peak_usage();
         $base = memory_get_usage();
         $huge = $reason(static fn () => $Huge->list());
         $grown = memory_get_peak_usage() - $base;
         yield new Assertion(description: 'a 40 MiB central directory and a 1 MiB single-entry central directory are refused unread')
            ->expect([$huge, $grown < 8_388_608, $reason(static fn () => (new Zip($makeSparseCd(1, 1_048_576)))->list())])
            ->to->be(['corrupt', true, 'corrupt'])
            ->assert();

         // # CRC-32 mismatch, corrupt deflate, non-final (BFINAL=0) deflate (M6b), short complete deflate (M6c), and trailing bytes
         $BadCrc = new Zip($archive([['path' => 'a.txt', 'data' => 'hello', 'crc' => 0x12345678]]));
         $validDeflate = (string) gzdeflate('hello world', 9);
         $CorruptDeflate = new Zip($archive([['path' => 'b.txt', 'packed' => "\xFF\xFF\xFF\xFF", 'size' => 11, 'crc' => crc32('hello world') & 0xFFFFFFFF]]));
         $TruncatedDeflate = new Zip($archive([['path' => 'c.txt', 'packed' => substr($validDeflate, 0, -2), 'size' => 11, 'crc' => crc32('hello world') & 0xFFFFFFFF]]));
         // Non-final raw deflate stored block (BFINAL=0, BTYPE=00, LEN=11, NLEN=~11) with exact size & valid CRC -> kills M6b independently
         $NonFinalDeflate = new Zip($archive([['path' => 'nf.txt', 'packed' => "\x00\x0b\x00\xf4\xff" . 'hello world', 'size' => 11, 'crc' => crc32('hello world') & 0xFFFFFFFF, 'method' => 8]]));
         // Complete deflate stream shorter than declared size with matching CRC of the shorter payload -> kills M6c independently
         $ShortDeflate = new Zip($archive([['path' => 'short.txt', 'packed' => (string) gzdeflate('hello', 9), 'size' => 11, 'crc' => crc32('hello') & 0xFFFFFFFF, 'method' => 8]]));
         $TrailingDeflate = new Zip($archive([['path' => 'd.txt', 'packed' => "{$validDeflate}JUNK", 'size' => 11, 'crc' => crc32('hello world') & 0xFFFFFFFF]]));
         $readResult = null;
         $crcRefusal = $reason(static function () use ($BadCrc, &$readResult): void {
            $readResult = $BadCrc->read($BadCrc->list()[0]);
         });
         yield new Assertion(description: 'CRC-32 mismatch discards read() output; corrupt, truncated, non-final (BFINAL=0), short-complete, and trailing-byte deflate streams are refused as corrupt')
            ->expect([
               $crcRefusal,
               $readResult,
               $reason(static fn () => $CorruptDeflate->read($CorruptDeflate->list()[0])),
               $reason(static fn () => $TruncatedDeflate->read($TruncatedDeflate->list()[0])),
               $reason(static fn () => $NonFinalDeflate->read($NonFinalDeflate->list()[0])),
               $reason(static fn () => $ShortDeflate->read($ShortDeflate->list()[0])),
               $reason(static fn () => $TrailingDeflate->read($TrailingDeflate->list()[0])),
            ])
            ->to->be(['crc', null, 'corrupt', 'corrupt', 'corrupt', 'corrupt', 'corrupt'])
            ->assert();

         // # Fast deterministic seeded fuzz pass inside the suite (400 mutated archives, strict E_ALL error trap)
         $seedArchiveA = Builder::build([
            ['path' => 'dir/', 'data' => '', 'method' => 0],
            ['path' => 'dir/a.txt', 'data' => str_repeat('bootgly-zip-', 64), 'method' => 8],
            ['path' => 'dir/b.json', 'data' => '{"k":"v"}', 'method' => 0],
         ]);
         $seedArchiveB = Builder::build([
            ['path' => 'dd.txt', 'data' => str_repeat('stream-', 40), 'method' => 8, 'dataDescriptor' => '16'],
         ], ['comment' => 'seed-comment']);
         $seeds = [$seedArchiveA, $seedArchiveB];

         $warnings = [];
         $unexpected = [];
         $fuzzFile = "{$directory}/fuzz-case.zip";
         $files[] = $fuzzFile;

         $state = 0x16011AC;
         $nextInt = static function (int $max) use (&$state): int {
            $state = (($state * 1103515245) + 12345) & 0x7FFFFFFF;

            return $max > 0 ? ($state % $max) : 0;
         };

         set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$warnings): bool {
            $warnings[] = "{$severity}: {$message} at {$file}:{$line}";

            return true;
         });
         try {
            for ($iter = 0; $iter < 400; $iter++) {
               $bytes = $seeds[$iter % 2];
               $len = strlen($bytes);
               $strategy = $iter % 5;

               if ($strategy === 0 && $len > 1) {
                  // Bit/byte flips
                  $flips = 1 + $nextInt(4);
                  for ($f = 0; $f < $flips; $f++) {
                     $pos = $nextInt($len);
                     $bytes[$pos] = chr(ord($bytes[$pos]) ^ (1 << $nextInt(8)));
                  }
               }
               else if ($strategy === 1 && $len > 1) {
                  // Truncation
                  $bytes = substr($bytes, 0, $nextInt($len));
               }
               else if ($strategy === 2 && $len > 4) {
                  // Inject signature or sentinel bytes at random offset
                  $tokens = ["PK\x05\x06", "PK\x06\x07", "PK\x01\x02", "PK\x03\x04", "\xFF\xFF\xFF\xFF", "\x00\x00\x00\x00", '../'];
                  $tok = $tokens[$nextInt(count($tokens))];
                  $pos = $nextInt($len);
                  $bytes = substr($bytes, 0, $pos) . $tok . substr($bytes, $pos);
               }
               else if ($strategy === 3 && $len > 22) {
                  // Append trailing bytes / fake comment tail
                  $bytes .= "PK\x05\x06" . str_repeat(chr($nextInt(256)), $nextInt(32));
               }
               else {
                  // Pure random bytes
                  $rLen = $nextInt(256);
                  $bytes = '';
                  for ($r = 0; $r < $rLen; $r++) {
                     $bytes .= chr($nextInt(256));
                  }
               }

               file_put_contents($fuzzFile, $bytes);
               try {
                  $FuzzZip = new Zip($fuzzFile, entries: 100, bytes: 1_048_576, ratio: 200);
                  foreach ($FuzzZip->list() as $entry) {
                     if ($entry['skipped'] === null) {
                        $FuzzZip->read($entry);
                     }
                  }
               }
               catch (Refusal) {
                  // Expected typed refusal
               }
               catch (Throwable $Throwable) {
                  $class = $Throwable::class;
                  $unexpected[] = "iter {$iter}: {$class}: {$Throwable->getMessage()}";
               }
            }
         }
         finally {
            restore_error_handler();
         }

         yield new Assertion(description: '400 deterministic mutated archives produce zero PHP warnings and zero non-Refusal throwables')
            ->expect([count($warnings), count($unexpected)])
            ->to->be([0, 0])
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
