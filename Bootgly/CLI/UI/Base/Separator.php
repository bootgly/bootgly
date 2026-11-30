<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\CLI\UI\Base;


use const BOOTGLY_TTY;
use function count;
use function implode;
use function intdiv;
use function is_string;
use function mb_scrub;
use function mb_str_split;
use function mb_strwidth;
use function ord;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function str_ends_with;
use function str_repeat;
use function strlen;
use function substr;
use InvalidArgumentException;

use Bootgly\ABI\Code\__String\Controls;
use Bootgly\ABI\Code\__String\Escapeable\Text\Formattable;
use Bootgly\ABI\Templates\Template\Escaped as TemplateEscaped;
use Bootgly\API\Component;
use Bootgly\CLI\Terminal;
use Bootgly\CLI\Terminal\Output;
use Bootgly\CLI\UI\Base\Frame\Borders;
use Bootgly\CLI\UI\Base\Separator\Alignments;


/**
 * Separator — one full-width horizontal line, with an optional title placed
 * left, centered or right. The line is drawn with a `Borders` glyph set or a
 * glyph string and spans the terminal width (80 columns when unknown) or a
 * given width. Every width is a display width: a wide or styled title is
 * measured by the columns it shows, and a title wider than the line is
 * cropped with an ellipsis — the separator is always exactly one row.
 */
class Separator extends Component
{
   use Formattable;


   /** Glyph columns kept before a left title (and after a right one) */
   private const int LEAD = 2;
   /** A complete plain SGR sequence — the only escape a title or color keeps */
   private const string SGR = '/(\e\[[0-9;]*m)/';
   /** A complete plain SGR sequence starting at the given offset */
   private const string ESCAPE = '/\G\e\[[0-9;]*m/';
   /**
    * Format and separator characters a title drops — a soft hyphen or an
    * Arabic number sign is drawn by many terminals, a bidi override reorders
    * the row, a line or paragraph separator breaks it; the zero width
    * (non-)joiners stay, as they shape what is around them
    */
   private const string FORMATS = '/(?![\x{200C}\x{200D}])[\p{Cf}\p{Zl}\p{Zp}]/u';
   /** Code points a terminal draws in no column of their own */
   private const string INVISIBLE = '/[\p{Mn}\p{Me}\x{200C}\x{200D}]/u';


   // * Config
   /** SGR decoration — null follows the TTY, false forces plain, true forces styled */
   public null|bool $decoration;
   /**
    * Line glyph — a `Borders` set draws its horizontal glyph (`Borders::None`
    * a blank line); a string repeats as a pattern, restarting on each side of
    * the title. A string is refused when empty, not UTF-8, or when it holds a
    * control, format, combining or line/paragraph-separator character.
    */
   public Borders|string $glyph {
      set (Borders|string $value) {
         // ? A glyph string must draw something on one row
         if (
            is_string($value) === true
            && (
               $value === ''
               // ! Invalid UTF-8 fails the match (`false`) — refused as well
               || preg_match('/[\p{Cc}\p{Cf}\p{Mn}\p{Me}\p{Zl}\p{Zp}]/u', $value) !== 0
            )
         ) {
            throw new InvalidArgumentException(
               'Separator glyph must be a non-empty string of printable UTF-8 characters.'
            );
         }

         $this->glyph = $value;
      }
   }
   /**
    * Line columns — `null` follows `Terminal::$width` (80 when unknown);
    * 0 and negative widths are refused.
    */
   public null|int $width {
      set (null|int $value) {
         // ? A line needs at least one column
         if ($value !== null && $value < 1) {
            throw new InvalidArgumentException(
               "Separator width must be at least 1 column, {$value} given."
            );
         }

         $this->width = $value;
      }
   }
   /** Title placement along the line */
   public Alignments $Alignment;
   /** Line color (Template markup, e.g. `@#Black:`) — only its SGR escapes are kept */
   public string $color;

   // * Data
   private Output $Output;
   /** Title shown inside the line (Template markup) — `''` draws a plain line */
   public string $title;

   // * Metadata
   // ...


   public function __construct (Output $Output)
   {
      $this->Output = $Output;

      // * Config
      $this->decoration = null;
      $this->glyph = Borders::Sharp;
      $this->width = null;
      $this->Alignment = Alignments::Center;
      $this->color = '@#Black:';

      // * Data
      $this->title = '';

      // * Metadata
      // ...
   }


   /**
    * Renders the separator line.
    *
    * @param int $mode `WRITE_OUTPUT` writes the line to the Output;
    *                  `RETURN_OUTPUT` returns it instead.
    *
    * @return null|string The line (with its trailing newline) on `RETURN_OUTPUT`; `null` otherwise.
    */
   public function render (int $mode = self::WRITE_OUTPUT): null|string
   {
      // ! Geometry — the terminal's width, 80 columns when it reports none
      $width = $this->width
         ?? ((isSet(Terminal::$width) === true && Terminal::$width > 0) ? Terminal::$width : 80);
      // ! Decoration — the color keeps its SGR escapes only
      $decorated = ($this->decoration ?? BOOTGLY_TTY) === true;
      $paint = '';
      if ($decorated === true) {
         preg_match_all(self::SGR, TemplateEscaped::render($this->color), $matches);
         $paint = implode('', $matches[1]);
      }
      $reset = $paint !== '' ? self::_RESET_FORMAT : '';
      // ! Title — the markup resolved, format characters dropped, every
      //   control escaped visibly (one row)
      $title = Controls::escape(
         (string) preg_replace(self::FORMATS, '', mb_scrub(TemplateEscaped::render($this->title), 'UTF-8')),
         SGR: true
      );
      if ($decorated === false) {
         $title = (string) preg_replace(self::SGR, '', $title);
      }
      $budget = $width - (2 * self::LEAD) - 2;
      $columns = $this->measure($title);

      // @ Plain line — no visible title, or no room for one
      if ($columns === 0 || $budget < 1) {
         $line = "{$paint}{$this->fill($width)}{$reset}";
      }
      else {
         // ? A title wider than its budget is cropped, never wrapped
         if ($columns > $budget) {
            [$title, $columns] = $this->crop($title, $budget);
         }
         // ? A title style never bleeds into the fill or the gap
         if (preg_match(self::SGR, $title) === 1 && str_ends_with($title, self::_RESET_FORMAT) === false) {
            $title .= self::_RESET_FORMAT;
         }

         // ! Fill columns on each side of ` title `
         $rest = $width - $columns - 2;
         [$left, $right] = match ($this->Alignment) {
            Alignments::Left => [self::LEAD, $rest - self::LEAD],
            Alignments::Right => [$rest - self::LEAD, self::LEAD],
            Alignments::Center => [intdiv($rest, 2), $rest - intdiv($rest, 2)]
         };

         $line = "{$paint}{$this->fill($left)}{$reset} {$title} {$paint}{$this->fill($right)}{$reset}";
      }

      // ?: Return
      if ($mode === self::RETURN_OUTPUT || $this->render === self::RETURN_OUTPUT) {
         return "{$line}\n";
      }

      // @ Write
      $this->Output->write("{$line}\n");

      // :
      return null;
   }

   /**
    * Fills a number of columns with the glyph pattern — a glyph that would
    * pass the last column is replaced by spaces, so the run is exact.
    */
   private function fill (int $columns): string
   {
      // ?
      if ($columns < 1) {
         return '';
      }

      $glyph = $this->glyph instanceof Borders
         ? ($this->glyph->map()['mid'] ?? ' ')
         : $this->glyph;

      // ! Pattern — each glyph with its display width (the set hook refused zero-width ones)
      $glyphs = [];
      foreach (mb_str_split($glyph) as $character) {
         $glyphs[] = [$character, mb_strwidth($character)];
      }
      $count = count($glyphs);

      // @@ Cycle the pattern until the columns are spent
      $run = '';
      $spent = 0;
      $index = 0;
      while ($spent < $columns) {
         [$character, $size] = $glyphs[$index % $count];
         $index++;

         // ? The glyph would pass the last column — pad the rest
         if ($spent + $size > $columns) {
            $run .= str_repeat(' ', $columns - $spent);
            break;
         }

         $run .= $character;
         $spent += $size;
      }

      // :
      return $run;
   }

   /**
    * Measures the columns a resolved title shows — SGR escapes and invisible
    * code points occupy none, wide glyphs count their real width.
    */
   private function measure (string $title): int
   {
      // :
      return mb_strwidth((string) preg_replace([self::SGR, self::INVISIBLE], '', $title));
   }

   /**
    * Crops a resolved title to a number of columns, ending in `…` — SGR
    * escapes are kept whole, an invisible code point stays with the glyph
    * before it, and a wide glyph that does not fit is dropped.
    *
    * @return array{0:string,1:int} The cropped title and the columns it shows.
    */
   private function crop (string $title, int $columns): array
   {
      // ! The title is valid UTF-8 (scrubbed), so a lead byte gives its code point's length
      $budget = $columns - 1;
      $kept = '';
      $spent = 0;
      $offset = 0;
      $length = strlen($title);

      // @@ Spend the budget beside the ellipsis on text only — one code point
      //    (or one escape) at a time, never the whole title at once
      while ($offset < $length) {
         // ? An escape costs nothing and is kept whole
         if ($title[$offset] === "\e" && preg_match(self::ESCAPE, $title, $match, 0, $offset) === 1) {
            $kept .= $match[0];
            $offset += strlen($match[0]);
            continue;
         }

         $byte = ord($title[$offset]);
         $character = substr($title, $offset, match (true) {
            $byte < 0xC0 => 1,
            $byte < 0xE0 => 2,
            $byte < 0xF0 => 3,
            default => 4,
         });
         $size = preg_match(self::INVISIBLE, $character) === 1 ? 0 : mb_strwidth($character);

         // ?: The cut lands here
         if ($spent + $size > $budget) {
            return ["{$kept}…", $spent + 1];
         }

         $kept .= $character;
         $offset += strlen($character);
         $spent += $size;
      }

      // :
      return ["{$kept}…", $spent + 1];
   }
}
