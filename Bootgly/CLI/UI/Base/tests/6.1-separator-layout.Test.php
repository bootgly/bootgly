<?php

namespace Bootgly\CLI\UI\Base;


use function assert;
use function json_encode;
use function mb_strwidth;
use function memory_get_peak_usage;
use function memory_get_usage;
use function memory_reset_peak_usage;
use function preg_replace;
use function rewind;
use function str_repeat;
use function stream_get_contents;
use function substr_count;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\CLI\Terminal;
use Bootgly\CLI\Terminal\Output;
use Bootgly\CLI\UI\Base\Frame\Borders;
use Bootgly\CLI\UI\Base\Separator\Alignments;


return new Test(
   description: 'Separator: full-width line, title per alignment, crop by display width, width source',
   test: function () {
      // ! The default width follows Terminal::$width — pin it, restore the runner's after
      $had = Terminal::$width;

      $Output = new Output('php://memory');
      $visible = static fn (string $line): string => (string) preg_replace('/\e\[[0-9;]*m/', '', $line);
      // ! Independent of the component's own metric — no title in the matrix below
      //   carries a zero-width code point, so plain display width is exact here
      $columns = static fn (string $line): int => mb_strwidth((string) preg_replace(['/\e\[[0-9;]*m/', '/\n$/'], '', $line));
      $build = static function (null|int $width = null) use ($Output): Separator {
         $Separator = new Separator($Output);
         $Separator->decoration = false;
         $Separator->width = $width;

         return $Separator;
      };

      try {
         // # A) Plain line — exactly the given width, one row
         $line = (string) $build(12)->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === str_repeat('─', 12) . "\n",
            description: 'a plain line spans exactly the width — got: ' . json_encode($line)
         );

         // # B) The width follows Terminal::$width when not given…
         Terminal::$width = 33;
         $line = (string) $build()->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === str_repeat('─', 33) . "\n",
            description: 'a null width follows Terminal::$width — got ' . $columns($line) . ' columns'
         );

         // # …and falls back to 80 columns when the terminal reports none
         foreach ([0, -5] as $reported) {
            Terminal::$width = $reported;
            $line = (string) $build()->render(Separator::RETURN_OUTPUT);

            yield assert(
               assertion: $line === str_repeat('─', 80) . "\n",
               description: "a terminal width of {$reported} falls back to 80 columns — got " . $columns($line)
            );
         }
         Terminal::$width = $had;

         // # C) Title per alignment — odd remainder: 30 − 5 − 2 = 23 fill columns
         $Separator = $build(30);
         $Separator->title = 'Build';
         $expected = [
            'Left'   => str_repeat('─', 2) . ' Build ' . str_repeat('─', 21),
            'Center' => str_repeat('─', 11) . ' Build ' . str_repeat('─', 12),
            'Right'  => str_repeat('─', 21) . ' Build ' . str_repeat('─', 2),
         ];
         foreach (Alignments::cases() as $Alignment) {
            $Separator->Alignment = $Alignment;
            $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

            yield assert(
               assertion: $line === "{$expected[$Alignment->name]}\n",
               description: "{$Alignment->name}: the title sits where its alignment says — got: " . json_encode($line)
            );
         }

         // # Even remainder: 31 − 5 − 2 = 24 → 12 / 12
         $Separator->width = 31;
         $Separator->Alignment = Alignments::Center;
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === str_repeat('─', 12) . ' Build ' . str_repeat('─', 12) . "\n",
            description: 'an even remainder splits evenly — got: ' . json_encode($line)
         );

         // # D) A wide title is measured by display width (CJK = 2 columns)
         $Separator = $build(20);
         $Separator->title = '日本';
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === str_repeat('─', 7) . ' 日本 ' . str_repeat('─', 7) . "\n",
            description: 'a wide title costs its display width — got: ' . json_encode($line)
         );

         // # A combining mark costs no column of its own
         $Separator->title = "Cafe\u{0301}";
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === str_repeat('─', 7) . " Cafe\u{0301} " . str_repeat('─', 7) . "\n",
            description: 'a combining mark is measured as zero columns — got: ' . json_encode($line)
         );

         // # Format characters are dropped — a soft hyphen would draw a column on
         //   most terminals, a bidi override would reorder the row
         $Separator->title = 'A' . str_repeat("\u{00AD}", 10);
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === str_repeat('─', 8) . ' A ' . str_repeat('─', 9) . "\n",
            description: 'soft hyphens are dropped from a title — got: ' . json_encode($line)
         );

         $Separator->title = "abc\u{202E}def";
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === str_repeat('─', 6) . ' abcdef ' . str_repeat('─', 6) . "\n",
            description: 'a bidi override is dropped from a title — got: ' . json_encode($line)
         );

         // # The zero-width joiner stays and costs nothing
         $Separator->width = 10;
         $Separator->title = "a\u{200D}b";
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === "─── a\u{200D}b ───\n",
            description: 'a zero-width joiner is kept at zero columns — got: ' . json_encode($line)
         );

         // # …so does the zero-width non-joiner; an enclosing mark costs nothing
         $Separator->title = "a\u{200C}b";
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === "─── a\u{200C}b ───\n",
            description: 'a zero-width non-joiner is kept at zero columns — got: ' . json_encode($line)
         );

         $Separator->title = "a\u{20DD}";
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === "─── a\u{20DD} ────\n",
            description: 'an enclosing mark is measured as zero columns — got: ' . json_encode($line)
         );

         // # Every other format character, and the line/paragraph separators, are dropped
         foreach (["a\u{200B}b", "a\u{2060}b", "a\u{FEFF}b", "a\u{2066}b\u{2069}", "a\u{200E}b", "a\u{E0041}b", "a\u{2028}\u{2029}b"] as $title) {
            $Separator->title = $title;
            $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

            yield assert(
               assertion: $line === "─── ab ───\n",
               description: 'the title ' . json_encode($title) . ' drops its format/separator characters — got: ' . json_encode($line)
            );
         }

         // # E) A styled title is measured on what it shows — markup costs nothing
         $Separator = $build(20);
         $Separator->decoration = true;
         $Separator->title = '@#red:Hi@;';
         $line = $visible((string) $Separator->render(Separator::RETURN_OUTPUT));

         yield assert(
            assertion: $line === str_repeat('─', 8) . ' Hi ' . str_repeat('─', 8) . "\n",
            description: 'a styled title costs only its visible columns — got: ' . json_encode($line)
         );

         // # F) A title wider than the line is cropped with an ellipsis — never wrapped
         $Separator = $build(20);
         $Separator->title = 'A title far wider than the twenty columns';
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === "── A title far w… ──\n",
            description: 'the crop keeps the head of the title — got: ' . json_encode($line)
         );
         yield assert(
            assertion: substr_count($line, "\n") === 1 && $columns($line) === 20,
            description: 'a cropped line is one row of exactly the width — got ' . $columns($line) . ' columns'
         );

         // # A title of exactly the budget (20 − 6 = 14 columns) is kept whole
         $Separator->title = 'Fourteen chars';
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === "── Fourteen chars ──\n",
            description: 'a title that fits the budget exactly is not cropped — got: ' . json_encode($line)
         );

         // # G) A wide title cropped by display width — 16 columns leave a
         //   10-column budget: 9 for text, and `タ` (2) would pass it, so it is
         //   dropped and the odd leftover column goes to the right fill
         $Separator = $build(16);
         $Separator->title = '日本語のタイトル';
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === "── 日本語の… ───\n",
            description: 'a wide title is cropped by display width, never mid-glyph — got: ' . json_encode($line)
         );

         // # A 4-byte wide code point (CJK Extension B) is cropped whole
         $Separator = $build(12);
         $Separator->title = str_repeat("\u{20000}", 5);
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === "── \u{20000}\u{20000}… ───\n",
            description: 'a 4-byte code point is cropped whole, never mid-sequence — got: ' . json_encode($line)
         );

         // # The 3-byte lead boundaries — E0 (Thai) and EF (Fullwidth) are cropped whole
         $Separator->title = str_repeat("\u{0E01}", 10);
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === "── " . str_repeat("\u{0E01}", 5) . "… ──\n",
            description: 'an E0-led code point is cropped whole — got: ' . json_encode($line)
         );

         $Separator->title = str_repeat("\u{FF21}", 6);
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === "── \u{FF21}\u{FF21}… ───\n",
            description: 'an EF-led wide code point is cropped whole — got: ' . json_encode($line)
         );

         // # H) A styled title cropped by display width keeps its escapes whole
         $Separator = $build(16);
         $Separator->decoration = true;
         $Separator->title = '@#cyan:Deployment@; finished';
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === "\e[90m──\e[0m \e[36mDeploymen…\e[0m \e[90m──\e[0m\n",
            description: 'a styled title is cropped on what it shows, its escapes kept and closed — got: ' . json_encode($line)
         );

         // # A cropped title keeps each combining mark with its base glyph
         $Separator = $build(12);
         $Separator->title = str_repeat("e\u{0301}", 7);
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === '── ' . str_repeat("e\u{0301}", 5) . "… ──\n",
            description: 'combining marks cost nothing in the crop — got: ' . json_encode($line)
         );

         // # A huge title is cropped without splitting it whole into memory —
         //   splitting 1 MB into code points peaks near 47 MB; the bound leaves
         //   room for the mbstring polyfills (WASM), whose measure peaks near 16 MB
         $Separator = $build(80);
         $Separator->title = str_repeat('a', 1000000);
         memory_reset_peak_usage();
         $before = memory_get_usage();
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);
         $peak = memory_get_peak_usage() - $before;

         yield assert(
            assertion: $columns($line) === 80 && $peak < 32 * 1048576,
            description: 'a 1 MB title is cropped in bounded memory — peak grew ' . $peak . ' bytes'
         );

         // # I) Budget edges — 6 columns leave no room; 7 leave one column
         $Separator = $build(6);
         $Separator->title = 'Title';
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === str_repeat('─', 6) . "\n",
            description: 'a line too narrow for a title draws plain — got: ' . json_encode($line)
         );

         $Separator->width = 7;
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === "── … ──\n",
            description: 'a one-column budget shows the ellipsis alone — got: ' . json_encode($line)
         );

         $Separator->title = 'x';
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === "── x ──\n",
            description: 'a one-column title fits a one-column budget — got: ' . json_encode($line)
         );

         // # J) A title that shows nothing draws the plain line, with no gap
         $Separator = $build(10);
         $Separator->title = '@*:@;';
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === str_repeat('─', 10) . "\n",
            description: 'a markup-only title draws the plain line — got: ' . json_encode($line)
         );

         // # K) The width invariant — every width, alignment, glyph and title
         //   lands on exactly one row of exactly the width
         $broken = [];
         $glyphs = [Borders::Sharp, Borders::None, 'ab', '漢', 'a漢'];
         $titles = ['', 'x', 'Fourteen chars', 'Fifteen chars!!', 'ab漢字', '日本語のタイトル'];
         foreach ([1, 2, 5, 6, 7, 8, 9, 10, 11, 12, 79, 80] as $width) {
            foreach (Alignments::cases() as $Alignment) {
               foreach ($glyphs as $glyph) {
                  foreach ($titles as $title) {
                     $Separator = $build($width);
                     $Separator->Alignment = $Alignment;
                     $Separator->glyph = $glyph;
                     $Separator->title = $title;
                     $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

                     if (substr_count($line, "\n") !== 1 || $columns($line) !== $width) {
                        $broken[] = "{$width}/{$Alignment->name}/" . json_encode($title) . ': ' . json_encode($line);
                     }
                  }
               }
            }
         }

         yield assert(
            assertion: $broken === [],
            description: 'every combination is one row of exactly the width — broken: ' . json_encode($broken)
         );

         // # L) WRITE_OUTPUT writes the same line to the Output and returns null
         $Separator = $build(10);
         $Separator->title = 'Ok';
         $returned = (string) $Separator->render(Separator::RETURN_OUTPUT);
         $result = $Separator->render();
         rewind($Output->stream);
         $written = (string) stream_get_contents($Output->stream);

         yield assert(
            assertion: $result === null && $written === $returned,
            description: 'WRITE_OUTPUT writes what RETURN_OUTPUT returns — got: ' . json_encode($written)
         );

         // # The `render` property selects RETURN_OUTPUT too
         $Separator->render = Separator::RETURN_OUTPUT;

         yield assert(
            assertion: $Separator->render() === $returned,
            description: 'the render property returns the line'
         );
      }
      finally {
         Terminal::$width = $had;
      }
   }
);
