<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

// Bootgly — the HPACK Huffman decode table (RFC 7541 Appendix B), byte-wide.
//
// Builds the canonical Huffman trie from `Huffman::CODES`/`LENGTHS` and walks
// every (trie node, octet) pair 8 bits deep: the node the octet leaves pending
// (-1 when it crosses EOS), the symbols it completes, and the nodes a block may
// end on (the all-ones path under 8 bits), and writes them as
// `Bootgly/WPI/Modules/HTTP2/HPACK/Huffman/Table.php`.
//
//    usage: php .github/scripts/huffman.php
//
// It refuses (exit 1, the table untouched) codes that are not a complete
// prefix code of 257 symbols, and any warning or failed write.

// ! Any warning, error or exception fails the run before the table is replaced
$fail = static function (string $reason): never {
   fwrite(STDERR, "huffman.php: {$reason}\n");
   exit(1);
};
set_error_handler(static function (int $level, string $message, string $file, int $line): never {
   throw new ErrorException($message, 0, $level, $file, $line);
});
set_exception_handler(static function (Throwable $Throwable) use ($fail): void {
   $fail($Throwable->getMessage());
});

// ! The RFC codes, from the class that documents them
$root = dirname(__DIR__, 2);
require "{$root}/Bootgly/WPI/Modules/HTTP2/HPACK/Huffman.php";
$codes = Bootgly\WPI\Modules\HTTP2\HPACK\Huffman::CODES;
$lengths = Bootgly\WPI\Modules\HTTP2\HPACK\Huffman::LENGTHS;

// ? 257 symbols (0..255 and EOS), each code 5..30 bits wide
if (count($codes) !== 257 || count($lengths) !== 257) {
   $fail('CODES/LENGTHS must hold 257 symbols');
}
foreach ($codes as $symbol => $code) {
   $length = $lengths[$symbol];
   if ($length < 5 || $length > 30 || $code < 0 || $code >= (1 << $length)) {
      $fail("symbol {$symbol}: code {$code} does not fit {$length} bits");
   }
}

// ! Trie: parallel child arrays; 0 is the root, -1 unset, a leaf -(symbol + 2)
$zero = [-1];
$one = [-1];
$nodes = 1;
$kraft = 0;

// @@ Insert the 257 codes, MSB first
foreach ($codes as $symbol => $code) {
   $kraft += 1 << (30 - $lengths[$symbol]);
   $node = 0;
   for ($bit = $lengths[$symbol] - 1; $bit >= 0; $bit--) {
      $side = ($code >> $bit) & 1;
      $child = $side === 0 ? $zero[$node] : $one[$node];
      if ($bit === 0) {
         // ? A leaf lands on a free slot: never on another code or its prefix
         if ($child !== -1) {
            $fail("symbol {$symbol}: its code collides with another one");
         }
         if ($side === 0) {
            $zero[$node] = -($symbol + 2);
         }
         else {
            $one[$node] = -($symbol + 2);
         }
         break;
      }

      // ? Never descend through a leaf: another code is a prefix of this one
      if ($child <= -2) {
         $fail("symbol {$symbol}: another code is a prefix of its code");
      }
      if ($child === -1) {
         $child = $nodes++;
         $zero[$child] = -1;
         $one[$child] = -1;
         if ($side === 0) {
            $zero[$node] = $child;
         }
         else {
            $one[$node] = $child;
         }
      }
      $node = $child;
   }
}

// ? A complete prefix code: Kraft sum exactly 1, 256 internal nodes
if ($kraft !== 1 << 30 || $nodes !== 256) {
   $fail("not a complete prefix code (Kraft {$kraft} / 2^30, {$nodes} nodes)");
}

// ! Accepting nodes: the all-ones path from the root, depth < 8
$accept = array_fill(0, $nodes, false);
$accept[0] = true;
$node = 0;
for ($depth = 1; $depth < 8; $depth++) {
   $node = $one[$node];
   if ($node < 0) {
      break;
   }
   $accept[$node] = true;
}

// @@ Flatten: every (node, octet), 8 bits through the trie
$next = [];
$emit = [];
for ($state = 0; $state < $nodes; $state++) {
   for ($octet = 0; $octet < 256; $octet++) {
      $node = $state;
      $output = '';
      $failed = false;

      for ($bit = 7; $bit >= 0; $bit--) {
         $node = (($octet >> $bit) & 1) === 0 ? $zero[$node] : $one[$node];
         if ($node <= -2) {
            $symbol = -$node - 2;
            // ? EOS inside the data
            if ($symbol === 256) {
               $failed = true;
               break;
            }
            $output .= chr($symbol);
            $node = 0;
         }
      }

      $next[] = $failed ? -1 : $node;
      $emit[] = $failed ? '' : $output;
   }
}

// ! PHP literals: printable ASCII as is, everything else as \xHH
$quote = static function (string $string): string {
   $literal = '';
   foreach (str_split($string) as $char) {
      $ord = ord($char);
      $literal .= ($ord >= 0x20 && $ord < 0x7f && strpbrk($char, '"\\$') === false)
         ? $char
         : sprintf('\x%02x', $ord);
   }
   return "\"{$literal}\"";
};

$source = <<<'PHP'
<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Modules\HTTP2\HPACK\Huffman;


/**
 * The HPACK Huffman decode table, one transition per octet (RFC 7541 Appendix B).
 *
 * Generated from `Huffman::CODES`/`LENGTHS` — never edited by hand. A state is a
 * node of the canonical Huffman trie (0 is the root, 256 nodes); a transition is
 * keyed `(state << 8) | octet`.
 */
final class Table
{
   // @ The state each transition leaves pending; -1 when it crosses EOS.
   public const array NEXT = [

PHP;
foreach (array_chunk($next, 32) as $row) {
   $line = implode(',', $row);
   $source .= "      {$line},\n";
}
$source .= "   ];\n   // @ The symbols each transition completes (0 to 2 octets).\n   public const array EMIT = [\n";
foreach (array_chunk($emit, 32) as $row) {
   $line = implode(',', array_map($quote, $row));
   $source .= "      {$line},\n";
}
$source .= "   ];\n   // @ Whether a block may end on each state: padding is a strict EOS prefix under 8 bits.\n   public const array ACCEPT = [\n";
foreach (array_chunk($accept, 16) as $row) {
   $line = implode(',', array_map(static fn (bool $value): string => $value ? 'true' : 'false', $row));
   $source .= "      {$line},\n";
}
$source .= "   ];\n}\n";

// @
$target = "{$root}/Bootgly/WPI/Modules/HTTP2/HPACK/Huffman/Table.php";
$temporary = "{$target}.tmp";
if (file_put_contents($temporary, $source) !== strlen($source) || rename($temporary, $target) === false) {
   $fail("cannot write {$target}");
}
printf("%s: %d states, %d transitions, %.1f KiB\n", $target, $nodes, count($next), strlen($source) / 1024);
