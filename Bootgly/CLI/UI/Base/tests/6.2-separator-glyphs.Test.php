<?php

namespace Bootgly\CLI\UI\Base;


use const BOOTGLY_TTY;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use function assert;
use function json_encode;
use function preg_match;
use function str_contains;
use function str_repeat;
use function substr_count;
use InvalidArgumentException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\CLI\Terminal\Output;
use Bootgly\CLI\UI\Base\Frame\Borders;
use Bootgly\CLI\UI\Base\Separator\Alignments;


return new Test(
   description: 'Separator: glyph sets and strings, refused widths and glyphs, plain vs decorated, one row always',
   test: function () {
      $Output = new Output('php://memory');
      $build = static function (int $width = 8) use ($Output): Separator {
         $Separator = new Separator($Output);
         $Separator->decoration = false;
         $Separator->width = $width;

         return $Separator;
      };

      // # A) Each Borders set draws its horizontal glyph; None draws a blank line
      $expected = [
         'Sharp'  => '─',
         'Round'  => '─',
         'Double' => '═',
         'Heavy'  => '━',
         'None'   => ' ',
      ];
      foreach (Borders::cases() as $Borders) {
         $Separator = $build();
         $Separator->glyph = $Borders;
         $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

         yield assert(
            assertion: $line === str_repeat($expected[$Borders->name], 8) . "\n",
            description: "Borders::{$Borders->name} draws its glyph — got: " . json_encode($line)
         );
      }

      // # Borders::None with a title — the sides are blank and the width holds
      $Separator = $build(11);
      $Separator->glyph = Borders::None;
      $Separator->title = 'Hey';
      $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

      yield assert(
         assertion: $line === "    Hey    \n",
         description: 'Borders::None keeps the title centered in blanks — got: ' . json_encode($line)
      );

      // # B) A glyph string repeats as a pattern, cut at the width
      $Separator = $build(5);
      $Separator->glyph = '-=';
      $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

      yield assert(
         assertion: $line === "-=-=-\n",
         description: 'a glyph string cycles and stops at the width — got: ' . json_encode($line)
      );

      // # The pattern restarts on each side of the title
      $Separator = $build(12);
      $Separator->glyph = 'ab';
      $Separator->Alignment = Alignments::Left;
      $Separator->title = 'T';
      $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

      yield assert(
         assertion: $line === "ab T abababa\n",
         description: 'each side starts the pattern over — got: ' . json_encode($line)
      );

      // # C) A wide glyph never passes the width — the odd column is padded
      $Separator = $build(7);
      $Separator->glyph = '＝';
      $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

      yield assert(
         assertion: $line === "＝＝＝ \n",
         description: 'a 2-column glyph fills 6 columns and pads the 7th — got: ' . json_encode($line)
      );

      $Separator->width = 1;
      $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

      yield assert(
         assertion: $line === " \n",
         description: 'a 2-column glyph on a 1-column line pads it — got: ' . json_encode($line)
      );

      $Separator = $build(3);
      $Separator->glyph = 'ab中';
      $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

      yield assert(
         assertion: $line === "ab \n",
         description: 'a wide glyph inside a pattern is padded at the edge — got: ' . json_encode($line)
      );

      // # D) Widths of 0 and below are refused; null is accepted after an int
      foreach ([0, -1, -80] as $width) {
         $refused = false;
         try {
            $build()->width = $width;
         }
         catch (InvalidArgumentException) {
            $refused = true;
         }

         yield assert(
            assertion: $refused === true,
            description: "a width of {$width} is refused"
         );
      }

      $Separator = $build();
      $Separator->width = null;

      yield assert(
         assertion: $Separator->width === null,
         description: 'a null width is accepted'
      );

      // # E) Glyph strings that cannot draw one row are refused
      $glyphs = ['', "\n", "\t", "\x7F", "\e", "-\e[31m", "\u{0301}", "\u{20DD}", "\u{200B}", "\u{FE0F}", "\u{009B}", "\u{2028}", "\u{2029}", "\xFF"];
      foreach ($glyphs as $glyph) {
         $refused = false;
         try {
            $build()->glyph = $glyph;
         }
         catch (InvalidArgumentException) {
            $refused = true;
         }

         yield assert(
            assertion: $refused === true,
            description: 'the glyph ' . json_encode($glyph, JSON_INVALID_UTF8_SUBSTITUTE) . ' is refused'
         );
      }

      // # F) Plain output carries zero escapes — the title's markup included
      $Separator = $build(20);
      $Separator->color = '@#cyan:';
      $Separator->title = '@#red:Hi@;';
      $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

      yield assert(
         assertion: $line === str_repeat('─', 8) . ' Hi ' . str_repeat('─', 8) . "\n",
         description: 'plain output strips every escape — got: ' . json_encode($line)
      );

      // # G) Decorated output paints each fill run and resets right after the title
      $Separator->color = '@#Black:';
      $Separator->decoration = true;
      $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

      yield assert(
         assertion: $line === "\e[90m" . str_repeat('─', 8) . "\e[0m \e[31mHi\e[0m \e[90m" . str_repeat('─', 8) . "\e[0m\n",
         description: 'decorated output paints the fill runs, never the title — got: ' . json_encode($line)
      );

      // # A title style left open is closed before the gap
      $Separator->title = '@!red:X';
      $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

      yield assert(
         assertion: str_contains($line, "X\e[0m \e[90m"),
         description: 'an open title style is reset before the trailing gap — got: ' . json_encode($line)
      );

      // # A title closed mid-way and opened again is reset before the gap —
      //   even with no line color to repaint the fill
      $Separator->title = '@#red:A@; @#blue:B';
      $Separator->color = '';
      $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

      yield assert(
         assertion: str_contains($line, "\e[34mB\e[0m ─"),
         description: 'a title style reopened after a reset is closed before the gap — got: ' . json_encode($line)
      );
      $Separator->color = '@#Black:';

      // # A hostile color keeps its SGR only
      $Separator->title = '';
      $Separator->width = 4;
      $Separator->color = "\e[2J\e]0;x\x07@#red:";
      $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

      yield assert(
         assertion: $line === "\e[31m────\e[0m\n",
         description: 'a color keeps nothing but its SGR — got: ' . json_encode($line)
      );
      $Separator->width = 20;

      // # A null decoration follows the terminal
      $Separator->color = '@#Black:';
      $Separator->title = 'Tty';
      $Separator->decoration = null;
      $followed = (string) $Separator->render(Separator::RETURN_OUTPUT);
      $Separator->decoration = BOOTGLY_TTY;
      $forced = (string) $Separator->render(Separator::RETURN_OUTPUT);

      yield assert(
         assertion: $followed === $forced,
         description: 'a null decoration renders as BOOTGLY_TTY says — got: ' . json_encode($followed)
      );
      $Separator->decoration = true;

      // # A color without SGR (or text in it) paints nothing and resets nothing
      $Separator->title = '';
      $Separator->color = 'plain text';
      $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

      yield assert(
         assertion: $line === str_repeat('─', 20) . "\n",
         description: 'a color without SGR escapes adds no bytes — got: ' . json_encode($line)
      );

      // # A raw C1 byte (not UTF-8) is scrubbed, never sent as an 8-bit CSI
      $Separator = $build(20);
      $Separator->title = "x\x9B2J";
      $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

      yield assert(
         assertion: preg_match('//u', $line) === 1 && str_contains($line, ' x?2J '),
         description: 'a raw 0x9B byte becomes `?` and the line is valid UTF-8 — got: ' . json_encode($line, JSON_INVALID_UTF8_SUBSTITUTE)
      );

      // # H) Hostile titles never break the row nor reach the terminal as escapes
      $titles = [
         "a\nb\rc\td",
         "x\e[2J\e[1;1Hy",
         "\e]0;title\x07ok",
         "\e]8;;https://example.com\e\\link\e]8;;\e\\",
         "\e7save\e8",
         "\ecreset",
         "\e[>1upush",
         "\e[4:3mcurly",
         "c1\u{009B}2J",
         "bad\xFFutf8",
      ];
      foreach ([false, true] as $decorated) {
         foreach ($titles as $title) {
            $Separator = $build(60);
            $Separator->decoration = $decorated;
            $Separator->color = '';
            $Separator->title = $title;
            $line = (string) $Separator->render(Separator::RETURN_OUTPUT);

            yield assert(
               assertion: substr_count($line, "\n") === 1
                  && str_contains($line, "\r") === false
                  && str_contains($line, "\e") === false
                  && str_contains($line, "\u{009B}") === false,
               description: 'the title ' . json_encode($title, JSON_INVALID_UTF8_SUBSTITUTE) . ' stays one row of plain text (decorated: ' . json_encode($decorated) . ') — got: ' . json_encode($line, JSON_INVALID_UTF8_SUBSTITUTE)
            );
         }
      }
   }
);
