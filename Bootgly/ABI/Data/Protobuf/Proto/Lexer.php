<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\Protobuf\Proto;


use function chr;
use function ctype_alnum;
use function ctype_alpha;
use function ctype_digit;
use function ctype_xdigit;
use function hexdec;
use function octdec;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;

use Bootgly\ABI\Data\Protobuf\Proto\Fault\Kinds;


/**
 * Pure-PHP proto3 lexical scanner with exact 1-based line and column tracking,
 * UTF-8 and NUL-byte enforcement, UTF-16 `\u` surrogate-pair decoding, compact
 * parallel-array token storage, and configurable byte/token limits.
 *
 * @internal
 */
final class Lexer
{
   /** Default maximum non-EOF token count per `.proto` file (262,143 + T_EOF = exact 2^18 Zend array capacity). */
   public const int MAX_TOKENS = 262_143;

   /** Identifier token (`[A-Za-z_][A-Za-z0-9_]*`). */
   public const int T_IDENT = 1;
   /** Unsigned integer literal token (decimal, `0x` hex, or `0` octal). */
   public const int T_INT = 2;
   /** Unsigned floating-point literal token. */
   public const int T_FLOAT = 3;
   /** Unescaped string literal token (from `"..."` or `'...'`). */
   public const int T_STRING = 4;
   /** Single-character punctuation token (`{ } ( ) [ ] < > ; , = . : / - +`). */
   public const int T_SYMBOL = 5;
   /** End-of-input sentinel token. */
   public const int T_EOF = 6;

   /** Permitted single-character punctuation symbols in proto3. */
   private const string SYMBOLS = '{}()[]<>;,=.:/-+';

   // * Data
   /** Raw proto3 UTF-8 source buffer. */
   private readonly string $source;
   /** Total byte length of `$source`. */
   private readonly int $length;
   /** Source file label for diagnostics. */
   private readonly string $name;
   /** Maximum permitted tokens (excluding `T_EOF`). */
   private readonly int $maxTokens;

   // * Metadata
   /** Current 0-based byte cursor inside `$source`. */
   private int $offset = 0;
   /** Current 1-based line number. */
   private int $line = 1;
   /** Current 1-based column number. */
   private int $column = 1;


   /**
    * @param string $source Raw proto3 source text.
    * @param string $name Source file label.
    * @param int $maxTokens Maximum permitted tokens.
    */
   private function __construct (string $source, string $name, int $maxTokens)
   {
      // * Data
      $this->source = $source;
      $this->length = strlen($source);
      $this->name = $name;
      $this->maxTokens = $maxTokens;
   }

   /**
    * Tokenize a proto3 source string into compact parallel packed lists
    * `[kinds, values, lines, columns]` ending with `T_EOF`.
    *
    * @param string $source Raw proto3 source text.
    * @param string $name Source file label for error reporting.
    * @param int $maxBytes Maximum accepted input byte length (`>= 0`).
    * @param int $maxTokens Maximum accepted token count (`>= 1`).
    *
    * @return array{0:list<int>,1:list<string>,2:list<int>,3:list<int>}
    *
    * @throws Fault On oversized input, token limit breach, NUL bytes, invalid UTF-8, or lexical errors.
    */
   public static function tokenize (
      string $source,
      string $name = 'schema.proto',
      int $maxBytes = 1_048_576,
      int $maxTokens = self::MAX_TOKENS,
   ): array
   {
      // ? Enforce byte limit BEFORE scanning or validating UTF-8
      $size = strlen($source);
      if ($maxBytes < 0 || $size > $maxBytes) {
         throw new Fault(
            Kinds::SizeExceeded,
            "Proto source size ({$size} bytes) exceeds limit of {$maxBytes} bytes.",
            $name,
            1,
            1,
         );
      }
      if ($maxTokens < 1) {
         throw new Fault(
            Kinds::LimitExceeded,
            "Maximum proto token count must be at least 1 ({$maxTokens}).",
            $name,
            1,
            1,
         );
      }

      // ? Reject NUL bytes with exact coordinates
      if (str_contains($source, "\0")) {
         [$nulLine, $nulCol] = self::locate($source);
         throw new Fault(
            Kinds::Syntax,
            'Proto source contains an illegal NUL byte.',
            $name,
            $nulLine,
            $nulCol,
         );
      }

      // ? Enforce valid UTF-8
      if (preg_match('//u', $source) !== 1) {
         throw new Fault(
            Kinds::Syntax,
            'Proto source is not valid UTF-8.',
            $name,
            1,
            1,
         );
      }

      // ! Strip optional leading UTF-8 BOM
      if (str_starts_with($source, "\xEF\xBB\xBF")) {
         $source = substr($source, 3);
      }

      $Lexer = new self($source, $name, $maxTokens);

      // :
      return $Lexer->scan();
   }

   /**
    * Scan all tokens into parallel packed lists until EOF, enforcing `$maxTokens`.
    *
    * @return array{0:list<int>,1:list<string>,2:list<int>,3:list<int>}
    */
   private function scan (): array
   {
      /** @var list<int> $kinds */
      $kinds = [];
      /** @var list<string> $values */
      $values = [];
      /** @var list<int> $lines */
      $lines = [];
      /** @var list<int> $columns */
      $columns = [];
      $count = 0;

      // @@
      while ($this->offset < $this->length) {
         $ch = $this->source[$this->offset];

         // # Whitespace
         if ($ch === ' ' || $ch === "\t" || $ch === "\v" || $ch === "\f") {
            $this->offset++;
            $this->column++;
            continue;
         }
         if ($ch === "\n") {
            $this->offset++;
            $this->line++;
            $this->column = 1;
            continue;
         }
         if ($ch === "\r") {
            $this->offset++;
            if ($this->offset < $this->length && $this->source[$this->offset] === "\n") {
               $this->offset++;
            }
            $this->line++;
            $this->column = 1;
            continue;
         }

         // # Comments (`//` and `/* ... */`)
         if ($ch === '/' && $this->offset + 1 < $this->length) {
            $next = $this->source[$this->offset + 1];
            if ($next === '/') {
               $this->offset += 2;
               $this->column += 2;
               while ($this->offset < $this->length && $this->source[$this->offset] !== "\n" && $this->source[$this->offset] !== "\r") {
                  $this->offset++;
                  $this->column++;
               }
               continue;
            }
            if ($next === '*') {
               $this->skip();
               continue;
            }
         }

         $startLine = $this->line;
         $startCol = $this->column;

         if ($count >= $this->maxTokens) {
            throw new Fault(
               Kinds::LimitExceeded,
               "Proto token count exceeds maximum limit of {$this->maxTokens}.",
               $this->name,
               $startLine,
               $startCol,
            );
         }

         // # String literal (`"..."` or `'...'`)
         if ($ch === '"' || $ch === "'") {
            $kinds[] = self::T_STRING;
            $values[] = $this->unquote($ch);
            $lines[] = $startLine;
            $columns[] = $startCol;
            $count++;
            continue;
         }

         // # Identifier (`[A-Za-z_][A-Za-z0-9_]*`)
         if (ctype_alpha($ch) || $ch === '_') {
            $start = $this->offset;
            $this->offset++;
            $this->column++;
            while ($this->offset < $this->length) {
               $c = $this->source[$this->offset];
               if (ctype_alnum($c) || $c === '_') {
                  $this->offset++;
                  $this->column++;
               }
               else {
                  break;
               }
            }
            $kinds[] = self::T_IDENT;
            $values[] = substr($this->source, $start, $this->offset - $start);
            $lines[] = $startLine;
            $columns[] = $startCol;
            $count++;
            continue;
         }

         // # Number literal (decimal, hex, octal, or float including leading `.digits`)
         if (
            ctype_digit($ch)
            || ($ch === '.' && $this->offset + 1 < $this->length && ctype_digit($this->source[$this->offset + 1]))
         ) {
            [$numKind, $numVal] = $this->measure($startLine, $startCol);
            $kinds[] = $numKind;
            $values[] = $numVal;
            $lines[] = $startLine;
            $columns[] = $startCol;
            $count++;
            continue;
         }

         // # Punctuation symbol
         if (str_contains(self::SYMBOLS, $ch)) {
            $this->offset++;
            $this->column++;
            $kinds[] = self::T_SYMBOL;
            $values[] = $ch;
            $lines[] = $startLine;
            $columns[] = $startCol;
            $count++;
            continue;
         }

         throw new Fault(
            Kinds::Syntax,
            "Unexpected character '{$ch}'.",
            $this->name,
            $startLine,
            $startCol,
         );
      }

      $kinds[] = self::T_EOF;
      $values[] = '';
      $lines[] = $this->line;
      $columns[] = $this->column;

      // :
      return [$kinds, $values, $lines, $columns];
   }

   /**
    * Skip a `/* ... * /` block comment, updating line and column counters.
    */
   private function skip (): void
   {
      $startLine = $this->line;
      $startCol = $this->column;
      $this->offset += 2;
      $this->column += 2;

      // @@
      while ($this->offset < $this->length) {
         $ch = $this->source[$this->offset];
         if ($ch === '*' && $this->offset + 1 < $this->length && $this->source[$this->offset + 1] === '/') {
            $this->offset += 2;
            $this->column += 2;

            return;
         }
         if ($ch === "\n") {
            $this->offset++;
            $this->line++;
            $this->column = 1;
         }
         else if ($ch === "\r") {
            $this->offset++;
            if ($this->offset < $this->length && $this->source[$this->offset] === "\n") {
               $this->offset++;
            }
            $this->line++;
            $this->column = 1;
         }
         else {
            $this->offset++;
            $this->column++;
         }
      }

      throw new Fault(
         Kinds::Syntax,
         'Unterminated block comment.',
         $this->name,
         $startLine,
         $startCol,
      );
   }

   /**
    * Scan and unescape a single- or double-quoted proto3 string literal,
    * supporting UTF-16 `\uD800..\uDBFF\uDC00..\uDFFF` surrogate pairs while
    * rejecting lone surrogates.
    *
    * @param string $quote Opening delimiter (`"` or `'`).
    *
    * @return string
    */
   private function unquote (string $quote): string
   {
      $startLine = $this->line;
      $startCol = $this->column;
      $this->offset++;
      $this->column++;

      $out = '';

      // @@
      while ($this->offset < $this->length) {
         $ch = $this->source[$this->offset];

         if ($ch === $quote) {
            $this->offset++;
            $this->column++;

            return $out;
         }

         if ($ch === "\n" || $ch === "\r") {
            throw new Fault(
               Kinds::Syntax,
               'Unterminated string literal before newline.',
               $this->name,
               $startLine,
               $startCol,
            );
         }

         if ($ch !== '\\') {
            $out .= $ch;
            $this->offset++;
            $this->column++;
            continue;
         }

         // @ Escape sequence
         $escLine = $this->line;
         $escCol = $this->column;
         $this->offset++;
         $this->column++;

         if ($this->offset >= $this->length) {
            throw new Fault(
               Kinds::Syntax,
               'Unterminated escape sequence in string literal.',
               $this->name,
               $escLine,
               $escCol,
            );
         }

         $esc = $this->source[$this->offset];
         $this->offset++;
         $this->column++;

         $simple = match ($esc) {
            'a' => "\x07",
            'b' => "\x08",
            'f' => "\x0C",
            'n' => "\n",
            'r' => "\r",
            't' => "\t",
            'v' => "\x0B",
            '\\' => '\\',
            "'" => "'",
            '"' => '"',
            '?' => '?',
            default => null,
         };

         if ($simple !== null) {
            $out .= $simple;
            continue;
         }

         // # Hex byte escape (`\xH` or `\xHH`)
         if ($esc === 'x' || $esc === 'X') {
            $hex = '';
            while (strlen($hex) < 2 && $this->offset < $this->length && ctype_xdigit($this->source[$this->offset])) {
               $hex .= $this->source[$this->offset];
               $this->offset++;
               $this->column++;
            }
            if ($hex === '') {
               throw new Fault(
                  Kinds::Syntax,
                  'Invalid hex escape sequence in string literal.',
                  $this->name,
                  $escLine,
                  $escCol,
               );
            }
            $out .= chr(((int) hexdec($hex)) & 0xFF);
            continue;
         }

         // # Octal byte escape (`\NNN`, 1..3 octal digits, <= 255)
         if ($esc >= '0' && $esc <= '7') {
            $oct = $esc;
            while (strlen($oct) < 3 && $this->offset < $this->length) {
               $c = $this->source[$this->offset];
               if ($c >= '0' && $c <= '7') {
                  $oct .= $c;
                  $this->offset++;
                  $this->column++;
               }
               else {
                  break;
               }
            }
            $value = (int) octdec($oct);
            if ($value > 255) {
               throw new Fault(
                  Kinds::Syntax,
                  "Octal escape '\\{$oct}' exceeds single-byte range 0..377.",
                  $this->name,
                  $escLine,
                  $escCol,
               );
            }
            $out .= chr($value & 0xFF);
            continue;
         }

         // # Unicode escapes (`\uHHHH` incl. UTF-16 surrogate pairs, or `\UHHHHHHHH`)
         if ($esc === 'u' || $esc === 'U') {
            $digits = $esc === 'u' ? 4 : 8;
            $hex = substr($this->source, $this->offset, $digits);
            if (strlen($hex) !== $digits || ctype_xdigit($hex) === false) {
               throw new Fault(
                  Kinds::Syntax,
                  "Invalid Unicode escape '\\{$esc}' in string literal.",
                  $this->name,
                  $escLine,
                  $escCol,
               );
            }
            $this->offset += $digits;
            $this->column += $digits;

            $codepoint = (int) hexdec($hex);
            if ($esc === 'u' && $codepoint >= 0xD800 && $codepoint <= 0xDBFF) {
               // @ Accept valid UTF-16 surrogate pair `\uD800..\uDBFF\uDC00..\uDFFF`
               if (
                  $this->offset + 6 <= $this->length
                  && $this->source[$this->offset] === '\\'
                  && $this->source[$this->offset + 1] === 'u'
               ) {
                  $loHex = substr($this->source, $this->offset + 2, 4);
                  if (strlen($loHex) === 4 && ctype_xdigit($loHex)) {
                     $lo = (int) hexdec($loHex);
                     if ($lo >= 0xDC00 && $lo <= 0xDFFF) {
                        $this->offset += 6;
                        $this->column += 6;
                        $combined = 0x10000 + (($codepoint - 0xD800) << 10) + ($lo - 0xDC00);
                        $out .= self::encode($combined);
                        continue;
                     }
                  }
               }

               throw new Fault(
                  Kinds::Syntax,
                  "Unpaired UTF-16 high surrogate U+{$hex} in string literal.",
                  $this->name,
                  $escLine,
                  $escCol,
               );
            }

            if ($codepoint > 0x10FFFF || ($codepoint >= 0xD800 && $codepoint <= 0xDFFF)) {
               throw new Fault(
                  Kinds::Syntax,
                  "Invalid Unicode code point U+{$hex} in string literal.",
                  $this->name,
                  $escLine,
                  $escCol,
               );
            }

            $out .= self::encode($codepoint);
            continue;
         }

         throw new Fault(
            Kinds::Syntax,
            "Invalid escape sequence '\\{$esc}' in string literal.",
            $this->name,
            $escLine,
            $escCol,
         );
      }

      throw new Fault(
         Kinds::Syntax,
         'Unterminated string literal.',
         $this->name,
         $startLine,
         $startCol,
      );
   }

   /**
    * Scan an unsigned integer or floating-point literal.
    *
    * @param int $startLine 1-based starting line.
    * @param int $startCol 1-based starting column.
    *
    * @return array{0:int,1:string}
    */
   private function measure (int $startLine, int $startCol): array
   {
      $start = $this->offset;
      $isFloat = false;

      // # Hexadecimal integer (`0x...` / `0X...`)
      if (
         $this->source[$this->offset] === '0'
         && $this->offset + 1 < $this->length
         && ($this->source[$this->offset + 1] === 'x' || $this->source[$this->offset + 1] === 'X')
      ) {
         $this->offset += 2;
         $this->column += 2;
         $hexStart = $this->offset;
         while ($this->offset < $this->length && ctype_xdigit($this->source[$this->offset])) {
            $this->offset++;
            $this->column++;
         }
         if ($this->offset === $hexStart) {
            throw new Fault(
               Kinds::Syntax,
               'Invalid hexadecimal literal: expected hex digit after 0x.',
               $this->name,
               $startLine,
               $startCol,
            );
         }
         $this->guard($startLine, $startCol);

         return [self::T_INT, substr($this->source, $start, $this->offset - $start)];
      }

      // # Integer or leading-dot float prefix
      if ($this->source[$this->offset] === '.') {
         $isFloat = true;
         $this->offset++;
         $this->column++;
         while ($this->offset < $this->length && ctype_digit($this->source[$this->offset])) {
            $this->offset++;
            $this->column++;
         }
      }
      else {
         while ($this->offset < $this->length && ctype_digit($this->source[$this->offset])) {
            $this->offset++;
            $this->column++;
         }

         if ($this->offset < $this->length && $this->source[$this->offset] === '.') {
            $isFloat = true;
            $this->offset++;
            $this->column++;
            while ($this->offset < $this->length && ctype_digit($this->source[$this->offset])) {
               $this->offset++;
               $this->column++;
            }
         }
      }

      // # Optional exponent (`[eE][+-]?[0-9]+`)
      if ($this->offset < $this->length && ($this->source[$this->offset] === 'e' || $this->source[$this->offset] === 'E')) {
         $isFloat = true;
         $this->offset++;
         $this->column++;
         if ($this->offset < $this->length && ($this->source[$this->offset] === '+' || $this->source[$this->offset] === '-')) {
            $this->offset++;
            $this->column++;
         }
         $expStart = $this->offset;
         while ($this->offset < $this->length && ctype_digit($this->source[$this->offset])) {
            $this->offset++;
            $this->column++;
         }
         if ($this->offset === $expStart) {
            throw new Fault(
               Kinds::Syntax,
               'Invalid floating-point exponent.',
               $this->name,
               $startLine,
               $startCol,
            );
         }
      }

      $this->guard($startLine, $startCol);
      $raw = substr($this->source, $start, $this->offset - $start);

      // ? Validate octal integer digits (leading `0` with non-float digits must be `0..7`)
      if ($isFloat === false && strlen($raw) > 1 && $raw[0] === '0') {
         $len = strlen($raw);
         for ($i = 1; $i < $len; $i++) {
            if ($raw[$i] > '7') {
               throw new Fault(
                  Kinds::Syntax,
                  "Invalid octal integer literal '{$raw}'.",
                  $this->name,
                  $startLine,
                  $startCol,
               );
            }
         }
      }

      // :
      return [$isFloat ? self::T_FLOAT : self::T_INT, $raw];
   }

   /**
    * Ensure a numeric literal is not immediately glued to an identifier suffix
    * (e.g. `123abc`).
    */
   private function guard (int $startLine, int $startCol): void
   {
      if ($this->offset < $this->length) {
         $c = $this->source[$this->offset];
         if (ctype_alpha($c) || $c === '_') {
            throw new Fault(
               Kinds::Syntax,
               "Invalid numeric literal suffix starting with '{$c}'.",
               $this->name,
               $startLine,
               $startCol,
            );
         }
      }
   }

   /**
    * Encode a validated Unicode scalar value into UTF-8 bytes without `ext-mbstring`.
    */
   private static function encode (int $cp): string
   {
      if ($cp >= 0 && $cp <= 0x7F) {
         return chr($cp);
      }
      if ($cp <= 0x7FF) {
         return chr(0xC0 | (($cp >> 6) & 0x1F))
            . chr(0x80 | ($cp & 0x3F));
      }
      if ($cp <= 0xFFFF) {
         return chr(0xE0 | (($cp >> 12) & 0x0F))
            . chr(0x80 | (($cp >> 6) & 0x3F))
            . chr(0x80 | ($cp & 0x3F));
      }

      // :
      return chr(0xF0 | (($cp >> 18) & 0x07))
         . chr(0x80 | (($cp >> 12) & 0x3F))
         . chr(0x80 | (($cp >> 6) & 0x3F))
         . chr(0x80 | ($cp & 0x3F));
   }

   /**
    * Locate the 1-based `[line, column]` of the first NUL byte in `$source`.
    *
    * @return array{0:int,1:int}
    */
   private static function locate (string $source): array
   {
      $line = 1;
      $column = 1;
      $len = strlen($source);
      for ($i = 0; $i < $len; $i++) {
         $c = $source[$i];
         if ($c === "\0") {
            return [$line, $column];
         }
         if ($c === "\n") {
            $line++;
            $column = 1;
         }
         else {
            $column++;
         }
      }

      // :
      return [$line, $column];
   }
}
