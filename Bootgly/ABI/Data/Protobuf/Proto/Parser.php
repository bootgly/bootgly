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


use function count;
use function explode;
use function hexdec;
use function is_bool;
use function is_int;
use function is_string;
use function octdec;
use function preg_match;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

use Bootgly\ABI\Data\Protobuf\Proto\AST\Document;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Enumeration;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Field;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Map;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Message;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Method;
use Bootgly\ABI\Data\Protobuf\Proto\AST\OneOf;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Service;
use Bootgly\ABI\Data\Protobuf\Proto\Fault\Kinds;


/**
 * Strict recursive-descent proto3 parser producing immutable `AST\Document`
 * trees while explicitly refusing proto2 and edition constructs.
 *
 * @internal
 */
final class Parser
{
   /** Largest valid protobuf field number (`2^29 - 1`). */
   public const int FIELD_MAX = 536_870_911;
   /** Start of protobuf implementation-reserved field numbers. */
   public const int RESERVED_MIN = 19_000;
   /** End of protobuf implementation-reserved field numbers. */
   public const int RESERVED_MAX = 19_999;
   /** Minimum signed 32-bit integer (`-2^31`) for enum values. */
   public const int INT32_MIN = -2_147_483_648;
   /** Maximum signed 32-bit integer (`2^31 - 1`) for enum values. */
   public const int INT32_MAX = 2_147_483_647;
   /**
    * Reserved PHP keywords illegal as segments of `option php_namespace`.
    *
    * @var array<string,true>
    */
   private const array PHP_KEYWORDS = [
      '__halt_compiler' => true, 'abstract' => true, 'and' => true, 'array' => true,
      'as' => true, 'bool' => true, 'break' => true, 'callable' => true, 'case' => true,
      'catch' => true, 'class' => true, 'clone' => true, 'const' => true, 'continue' => true,
      'declare' => true, 'default' => true, 'die' => true, 'do' => true, 'echo' => true,
      'else' => true, 'elseif' => true, 'empty' => true, 'enddeclare' => true,
      'endfor' => true, 'endforeach' => true, 'endif' => true, 'endswitch' => true,
      'endwhile' => true, 'enum' => true, 'eval' => true, 'exit' => true, 'extends' => true,
      'false' => true, 'final' => true, 'finally' => true, 'float' => true, 'fn' => true,
      'for' => true, 'foreach' => true, 'function' => true, 'global' => true, 'goto' => true,
      'if' => true, 'implements' => true, 'include' => true, 'include_once' => true,
      'instanceof' => true, 'insteadof' => true, 'int' => true, 'interface' => true,
      'isset' => true, 'iterable' => true, 'list' => true, 'match' => true, 'mixed' => true,
      'namespace' => true, 'never' => true, 'new' => true, 'null' => true, 'object' => true,
      'or' => true, 'parent' => true, 'print' => true, 'private' => true,
      'protected' => true, 'public' => true, 'readonly' => true, 'require' => true,
      'require_once' => true, 'return' => true, 'self' => true, 'static' => true,
      'string' => true, 'switch' => true, 'throw' => true, 'trait' => true, 'true' => true,
      'try' => true, 'unset' => true, 'use' => true, 'var' => true, 'void' => true,
      'while' => true, 'xor' => true, 'yield' => true,
   ];

   // * Data
   /** @var list<int> Token kinds from `Lexer::tokenize()`. */
   private readonly array $kinds;
   /** @var list<string> Token values from `Lexer::tokenize()`. */
   private readonly array $values;
   /** @var list<int> 1-based token lines from `Lexer::tokenize()`. */
   private readonly array $lines;
   /** @var list<int> 1-based token columns from `Lexer::tokenize()`. */
   private readonly array $columns;
   /** Total token count. */
   private readonly int $count;
   /** Source file label for diagnostics. */
   private readonly string $name;
   /** Maximum allowed message/enum/block nesting depth. */
   private readonly int $maxDepth;

   // * Metadata
   /** Current token index. */
   private int $index = 0;


   /**
    * @param list<int> $kinds Token kinds.
    * @param list<string> $values Token values.
    * @param list<int> $lines Token lines.
    * @param list<int> $columns Token columns.
    * @param string $name Source file label.
    * @param int $maxDepth Maximum nesting depth (`>= 1`).
    */
   private function __construct (
      array $kinds,
      array $values,
      array $lines,
      array $columns,
      string $name,
      int $maxDepth,
   )
   {
      // * Data
      $this->kinds = $kinds;
      $this->values = $values;
      $this->lines = $lines;
      $this->columns = $columns;
      $this->count = count($kinds);
      $this->name = $name;
      $this->maxDepth = $maxDepth;
   }

   /**
    * Lex and parse a single `.proto` source string into an immutable
    * `AST\Document`.
    *
    * @param string $source Raw proto3 source text.
    * @param string $name Source file label for diagnostics.
    * @param int $maxBytes Maximum input byte length (`>= 0`).
    * @param int $maxDepth Maximum nesting depth (`>= 1`).
    * @param int $maxTokens Maximum token count (`>= 1`).
    *
    * @return Document
    *
    * @throws Fault On lexical, syntax, proto2/edition, identifier, or limit failures.
    */
   public static function parse (
      string $source,
      string $name = 'schema.proto',
      int $maxBytes = 1_048_576,
      int $maxDepth = 64,
      int $maxTokens = Lexer::MAX_TOKENS,
   ): Document
   {
      if ($maxDepth < 1) {
         throw new Fault(
            Kinds::DepthExceeded,
            "Maximum proto nesting depth must be at least 1 ({$maxDepth}).",
            $name,
            1,
            1,
         );
      }

      [$kinds, $values, $lines, $columns] = Lexer::tokenize($source, $name, $maxBytes, $maxTokens);
      $Parser = new self($kinds, $values, $lines, $columns, $name, $maxDepth);

      // :
      return $Parser->run();
   }

   /**
    * Parse a full proto3 document starting with `syntax = "proto3";`.
    */
   private function run (): Document
   {
      // ? Require explicit `syntax = "proto3";` as the first declaration
      $first = $this->peek();
      if ($first[0] === Lexer::T_IDENT && $first[1] === 'edition') {
         throw new Fault(
            Kinds::UnsupportedProto2,
            "Protobuf editions ('edition = ...') are not supported; only syntax = \"proto3\" is supported.",
            $this->name,
            $first[2],
            $first[3],
         );
      }
      if ($first[0] !== Lexer::T_IDENT || $first[1] !== 'syntax') {
         throw new Fault(
            Kinds::UnsupportedProto2,
            'Missing explicit `syntax = "proto3";` declaration (proto2 implicit syntax is not supported).',
            $this->name,
            $first[2],
            $first[3],
         );
      }

      $this->take();
      $this->expect(Lexer::T_SYMBOL, '=');
      $syntaxToken = $this->peek();
      if ($syntaxToken[0] !== Lexer::T_STRING) {
         throw new Fault(
            Kinds::Syntax,
            'Expected string literal after `syntax =`.',
            $this->name,
            $syntaxToken[2],
            $syntaxToken[3],
         );
      }
      $syntax = $this->quote();
      $this->expect(Lexer::T_SYMBOL, ';');

      if ($syntax !== 'proto3') {
         throw new Fault(
            Kinds::UnsupportedProto2,
            "Unsupported protobuf syntax '{$syntax}'; only \"proto3\" is supported.",
            $this->name,
            $syntaxToken[2],
            $syntaxToken[3],
         );
      }

      // ! Accumulate top-level declarations
      $package = '';
      $hasPackage = false;
      $phpNamespace = null;
      /** @var array<string,bool|float|int|string> $options */
      $options = [];
      /** @var list<array{path:string,public:bool}> $imports */
      $imports = [];
      /** @var array<int,array{0:int,1:int}> $importLocations */
      $importLocations = [];
      /** @var list<Enumeration> $Enums */
      $Enums = [];
      /** @var list<Message> $Messages */
      $Messages = [];
      /** @var list<Service> $Services */
      $Services = [];

      // @@
      while ($this->peek()[0] !== Lexer::T_EOF) {
         $token = $this->peek();

         if ($token[0] === Lexer::T_SYMBOL && $token[1] === ';') {
            $this->take();
            continue;
         }

         if ($token[0] !== Lexer::T_IDENT) {
            throw new Fault(
               Kinds::Syntax,
               "Unexpected token '{$token[1]}' at top level.",
               $this->name,
               $token[2],
               $token[3],
            );
         }

         switch ($token[1]) {
            case 'package':
               if ($hasPackage) {
                  throw new Fault(
                     Kinds::Syntax,
                     'Duplicate `package` declaration.',
                     $this->name,
                     $token[2],
                     $token[3],
                  );
               }
               $this->take();
               $package = $this->qualify(allowLeadingDot: false);
               $this->expect(Lexer::T_SYMBOL, ';');
               $hasPackage = true;
               break;

            case 'import':
               [$importEntry, $importLoc] = $this->import();
               $importLocations[count($imports)] = $importLoc;
               $imports[] = $importEntry;
               break;

            case 'option':
               [$optName, $optValue, $optLine, $optCol] = $this->configure(0);
               if ($optName === 'php_namespace') {
                  if (is_string($optValue) === false) {
                     throw new Fault(
                        Kinds::InvalidOption,
                        'Option `php_namespace` must be a string literal.',
                        $this->name,
                        $optLine,
                        $optCol,
                     );
                  }
                  if ($phpNamespace !== null) {
                     throw new Fault(
                        Kinds::InvalidOption,
                        'Duplicate `option php_namespace` declaration.',
                        $this->name,
                        $optLine,
                        $optCol,
                     );
                  }
                  $this->verify($optValue, $optLine, $optCol);
                  $phpNamespace = $optValue;
               }
               if ($optValue !== null) {
                  $options[$optName] = $optValue;
               }
               break;

            case 'message':
               $Messages[] = $this->define($package, 1);
               break;

            case 'enum':
               $Enums[] = $this->enumerate($package, 1);
               break;

            case 'service':
               $Services[] = $this->serve($package);
               break;

            case 'extend':
               throw new Fault(
                  Kinds::UnsupportedProto2,
                  'Proto2 `extend` blocks are not supported in Bootgly proto3.',
                  $this->name,
                  $token[2],
                  $token[3],
               );

            case 'syntax':
            case 'edition':
               throw new Fault(
                  Kinds::Syntax,
                  "Duplicate or misplaced `{$token[1]}` declaration.",
                  $this->name,
                  $token[2],
                  $token[3],
               );

            default:
               throw new Fault(
                  Kinds::Syntax,
                  "Unexpected top-level statement starting with '{$token[1]}'.",
                  $this->name,
                  $token[2],
                  $token[3],
               );
         }
      }

      // :
      return new Document(
         name: $this->name,
         package: $package,
         phpNamespace: $phpNamespace,
         options: $options,
         imports: $imports,
         Enums: $Enums,
         Messages: $Messages,
         Services: $Services,
         importLocations: $importLocations,
      );
   }

   /**
    * Parse an `import [public] "path.proto";` directive.
    *
    * @return array{0:array{path:string,public:bool},1:array{0:int,1:int}}
    */
   private function import (): array
   {
      $start = $this->take();
      $public = false;

      $next = $this->peek();
      if ($next[0] === Lexer::T_IDENT) {
         if ($next[1] === 'public') {
            $public = true;
            $this->take();
         }
         else if ($next[1] === 'weak') {
            throw new Fault(
               Kinds::UnsupportedProto2,
               'Weak imports (`import weak`) are not supported in Bootgly proto3.',
               $this->name,
               $next[2],
               $next[3],
            );
         }
         else {
            throw new Fault(
               Kinds::Syntax,
               "Unexpected import modifier '{$next[1]}'.",
               $this->name,
               $next[2],
               $next[3],
            );
         }
      }

      $pathToken = $this->peek();
      if ($pathToken[0] !== Lexer::T_STRING) {
         throw new Fault(
            Kinds::Syntax,
            'Expected string literal path in `import` statement.',
            $this->name,
            $pathToken[2],
            $pathToken[3],
         );
      }
      $path = $this->quote();
      if ($path === '') {
         throw new Fault(
            Kinds::Syntax,
            'Import path cannot be empty.',
            $this->name,
            $pathToken[2],
            $pathToken[3],
         );
      }

      $this->expect(Lexer::T_SYMBOL, ';');

      // :
      return [
         ['path' => $path, 'public' => $public],
         [$start[2], $start[3]],
      ];
   }

   /**
    * Parse an `option <name> = <constant>;` statement.
    *
    * @param int $depth Current nesting depth for aggregate option blocks.
    *
    * @return array{0:string,1:null|bool|float|int|string,2:int,3:int}
    */
   private function configure (int $depth): array
   {
      $start = $this->take();
      $optName = $this->label();
      $this->expect(Lexer::T_SYMBOL, '=');
      $value = $this->read($depth);
      $this->expect(Lexer::T_SYMBOL, ';');

      // :
      return [$optName, $value, $start[2], $start[3]];
   }

   /**
    * Parse an option name: `( ident | '(' fullIdent ')' ) ( '.' ident )*`.
    */
   private function label (): string
   {
      if ($this->match(Lexer::T_SYMBOL, '(')) {
         $this->take();
         $inner = $this->qualify(allowLeadingDot: true);
         $this->expect(Lexer::T_SYMBOL, ')');
         $name = "({$inner})";
      }
      else {
         $tok = $this->name();
         $name = $tok[1];
      }

      // @@
      while ($this->match(Lexer::T_SYMBOL, '.')) {
         $this->take();
         if ($this->match(Lexer::T_SYMBOL, '(')) {
            $this->take();
            $inner = $this->qualify(allowLeadingDot: true);
            $this->expect(Lexer::T_SYMBOL, ')');
            $name .= ".({$inner})";
         }
         else {
            $part = $this->name();
            $name .= ".{$part[1]}";
         }
      }

      // :
      return $name;
   }

   /**
    * Parse a proto3 option constant value (bool, int, float, string, ident, or
    * aggregate `{ ... }` block returning `null`).
    *
    * @param int $depth Current block nesting depth.
    */
   private function read (int $depth): null|bool|float|int|string
   {
      $tok = $this->peek();

      // # Aggregate option block `{ ... }`
      if ($tok[0] === Lexer::T_SYMBOL && $tok[1] === '{') {
         $this->skip('{', '}', $depth);

         return null;
      }

      // # String literal (with proto3 adjacent string concatenation)
      if ($tok[0] === Lexer::T_STRING) {
         return $this->quote();
      }

      // # Signed number or signed inf/nan
      if ($tok[0] === Lexer::T_SYMBOL && ($tok[1] === '-' || $tok[1] === '+')) {
         $sign = $this->take()[1];
         $num = $this->peek();
         if ($num[0] === Lexer::T_INT) {
            $this->take();

            return $this->decode($num[1], $sign === '-', $num[2], $num[3]);
         }
         if ($num[0] === Lexer::T_FLOAT) {
            $this->take();
            $f = (float) $num[1];

            return $sign === '-' ? -$f : $f;
         }
         if ($num[0] === Lexer::T_IDENT && ($num[1] === 'inf' || $num[1] === 'nan')) {
            $this->take();

            return "{$sign}{$num[1]}";
         }

         throw new Fault(
            Kinds::Syntax,
            "Expected number after '{$sign}' in option value.",
            $this->name,
            $num[2],
            $num[3],
         );
      }

      // # Unsigned int / float
      if ($tok[0] === Lexer::T_INT) {
         $this->take();

         return $this->decode($tok[1], false, $tok[2], $tok[3]);
      }
      if ($tok[0] === Lexer::T_FLOAT) {
         $this->take();

         return (float) $tok[1];
      }

      // # Bool or full identifier (e.g. enum constant or `true`/`false`)
      if ($tok[0] === Lexer::T_IDENT) {
         if ($tok[1] === 'true' && $this->peek(1)[1] !== '.') {
            $this->take();

            return true;
         }
         if ($tok[1] === 'false' && $this->peek(1)[1] !== '.') {
            $this->take();

            return false;
         }

         return $this->qualify(allowLeadingDot: false);
      }

      throw new Fault(
         Kinds::Syntax,
         "Unexpected option value token '{$tok[1]}'.",
         $this->name,
         $tok[2],
         $tok[3],
      );
   }

   /**
    * Skip a balanced `{ ... }` or `[ ... ]` aggregate option block while
    * enforcing `$maxDepth`.
    */
   private function skip (string $open, string $close, int $depth): void
   {
      if ($depth + 1 > $this->maxDepth) {
         $tok = $this->peek();
         throw new Fault(
            Kinds::DepthExceeded,
            "Option block nesting exceeds maximum depth of {$this->maxDepth}.",
            $this->name,
            $tok[2],
            $tok[3],
         );
      }

      $start = $this->expect(Lexer::T_SYMBOL, $open);

      // @@
      while ($this->peek()[0] !== Lexer::T_EOF) {
         $tok = $this->peek();
         if ($tok[0] === Lexer::T_SYMBOL && $tok[1] === $close) {
            $this->take();

            return;
         }
         if ($tok[0] === Lexer::T_SYMBOL && $tok[1] === '{') {
            $this->skip('{', '}', $depth + 1);
            continue;
         }
         if ($tok[0] === Lexer::T_SYMBOL && $tok[1] === '[') {
            $this->skip('[', ']', $depth + 1);
            continue;
         }
         $this->take();
      }

      throw new Fault(
         Kinds::Syntax,
         "Unterminated '{$open}...{$close}' option block.",
         $this->name,
         $start[2],
         $start[3],
      );
   }

   /**
    * Parse a `message <Name> { ... }` declaration.
    */
   private function define (string $scope, int $depth): Message
   {
      $start = $this->take();
      if ($depth > $this->maxDepth) {
         throw new Fault(
            Kinds::DepthExceeded,
            "Message nesting exceeds maximum depth of {$this->maxDepth}.",
            $this->name,
            $start[2],
            $start[3],
         );
      }

      $nameTok = $this->name();
      $msgName = $nameTok[1];
      $fullName = $scope !== '' ? "{$scope}.{$msgName}" : $msgName;

      $this->expect(Lexer::T_SYMBOL, '{');

      /** @var list<Field> $Fields */
      $Fields = [];
      /** @var list<Map> $Maps */
      $Maps = [];
      /** @var list<OneOf> $OneOfs */
      $OneOfs = [];
      /** @var list<Message> $NestedMessages */
      $NestedMessages = [];
      /** @var list<Enumeration> $NestedEnums */
      $NestedEnums = [];
      /** @var list<array{0:int,1:int}> $reservedNumbers */
      $reservedNumbers = [];
      /** @var list<string> $reservedNames */
      $reservedNames = [];

      // @@
      while ($this->match(Lexer::T_SYMBOL, '}') === false) {
         $tok = $this->peek();
         if ($tok[0] === Lexer::T_EOF) {
            throw new Fault(
               Kinds::Syntax,
               "Unterminated message '{$msgName}' (missing '}').",
               $this->name,
               $start[2],
               $start[3],
            );
         }

         if ($tok[0] === Lexer::T_SYMBOL && $tok[1] === ';') {
            $this->take();
            continue;
         }

         if ($tok[0] === Lexer::T_IDENT) {
            $next = $this->peek(1);
            $next2 = $this->peek(2);

            // # Nested message
            if ($tok[1] === 'message' && $next[0] === Lexer::T_IDENT && $next2[0] === Lexer::T_SYMBOL && $next2[1] === '{') {
               $NestedMessages[] = $this->define($fullName, $depth + 1);
               continue;
            }

            // # Nested enum
            if ($tok[1] === 'enum' && $next[0] === Lexer::T_IDENT && $next2[0] === Lexer::T_SYMBOL && $next2[1] === '{') {
               $NestedEnums[] = $this->enumerate($fullName, $depth + 1);
               continue;
            }

            // # Oneof group
            if ($tok[1] === 'oneof' && $next[0] === Lexer::T_IDENT && $next2[0] === Lexer::T_SYMBOL && $next2[1] === '{') {
               $OneOfs[] = $this->group($depth);
               continue;
            }

            // # Option statement
            if (
               $tok[1] === 'option'
               && (
                  ($next[0] === Lexer::T_SYMBOL && $next[1] === '(')
                  || ($next[0] === Lexer::T_IDENT && ($next2[1] === '=' || $next2[1] === '.'))
               )
            ) {
               $this->configure($depth);
               continue;
            }

            // # Reserved numbers or names
            if (
               $tok[1] === 'reserved'
               && ($next[0] === Lexer::T_INT || $next[0] === Lexer::T_STRING || ($next[0] === Lexer::T_SYMBOL && $next[1] === '-'))
            ) {
               [$nums, $names] = $this->reserve(enumMode: false);
               foreach ($nums as $range) {
                  $reservedNumbers[] = $range;
               }
               foreach ($names as $rName) {
                  $reservedNames[] = $rName;
               }
               continue;
            }

            // # Proto2 refusals (with contextual-keyword lookahead so `<kw> <field> = 1;` stays valid proto3)
            if ($tok[1] === 'extensions' && $next[0] === Lexer::T_INT) {
               throw new Fault(
                  Kinds::UnsupportedProto2,
                  'Proto2 `extensions` declarations are not supported in Bootgly proto3.',
                  $this->name,
                  $tok[2],
                  $tok[3],
               );
            }
            if ($tok[1] === 'extend' && $this->extend()) {
               throw new Fault(
                  Kinds::UnsupportedProto2,
                  'Proto2 `extend` blocks are not supported in Bootgly proto3.',
                  $this->name,
                  $tok[2],
                  $tok[3],
               );
            }
            if ($tok[1] === 'required' && ($next2[0] !== Lexer::T_SYMBOL || $next2[1] !== '=')) {
               throw new Fault(
                  Kinds::UnsupportedProto2,
                  'Proto2 `required` field label is not supported in Bootgly proto3.',
                  $this->name,
                  $tok[2],
                  $tok[3],
               );
            }
            if (
               $tok[1] === 'group'
               && $next[0] === Lexer::T_IDENT
               && $this->inspect(2)
            ) {
               throw new Fault(
                  Kinds::UnsupportedProto2,
                  'Proto2 `group` fields are not supported in Bootgly proto3.',
                  $this->name,
                  $tok[2],
                  $tok[3],
               );
            }

            // # Map field
            if ($tok[1] === 'map' && $next[0] === Lexer::T_SYMBOL && $next[1] === '<') {
               $Maps[] = $this->map($depth);
               continue;
            }
         }

         // # Regular / repeated / optional field
         $Fields[] = $this->declare(oneof: null, depth: $depth);
      }

      $this->expect(Lexer::T_SYMBOL, '}');

      // :
      return new Message(
         name: $msgName,
         fullName: $fullName,
         Fields: $Fields,
         Maps: $Maps,
         OneOfs: $OneOfs,
         Messages: $NestedMessages,
         Enums: $NestedEnums,
         reservedNumbers: $reservedNumbers,
         reservedNames: $reservedNames,
         line: $nameTok[2],
         column: $nameTok[3],
      );
   }

   /**
    * Parse a `oneof <name> { ... }` block.
    */
   private function group (int $depth): OneOf
   {
      $start = $this->take();
      $nameTok = $this->name();
      $groupName = $nameTok[1];

      $this->expect(Lexer::T_SYMBOL, '{');

      /** @var list<Field> $Fields */
      $Fields = [];

      // @@
      while ($this->match(Lexer::T_SYMBOL, '}') === false) {
         $tok = $this->peek();
         if ($tok[0] === Lexer::T_EOF) {
            throw new Fault(
               Kinds::Syntax,
               "Unterminated oneof '{$groupName}' (missing '}').",
               $this->name,
               $start[2],
               $start[3],
            );
         }

         if ($tok[0] === Lexer::T_SYMBOL && $tok[1] === ';') {
            $this->take();
            continue;
         }

         if ($tok[0] === Lexer::T_IDENT) {
            $next = $this->peek(1);
            $next2 = $this->peek(2);
            $isFieldType = $next[0] === Lexer::T_IDENT && $next2[0] === Lexer::T_SYMBOL && $next2[1] === '=';

            if (
               $tok[1] === 'option'
               && (
                  ($next[0] === Lexer::T_SYMBOL && $next[1] === '(')
                  || ($next[0] === Lexer::T_IDENT && ($next2[1] === '=' || $next2[1] === '.'))
               )
            ) {
               $this->configure($depth);
               continue;
            }

            if (
               ($tok[1] === 'required' && $isFieldType === false)
               || ($tok[1] === 'group' && $next[0] === Lexer::T_IDENT && $this->inspect(2))
            ) {
               throw new Fault(
                  Kinds::UnsupportedProto2,
                  "Proto2 `{$tok[1]}` construct is not supported inside oneof '{$groupName}'.",
                  $this->name,
                  $tok[2],
                  $tok[3],
               );
            }

            if (($tok[1] === 'repeated' || $tok[1] === 'optional') && $isFieldType === false) {
               throw new Fault(
                  Kinds::InvalidField,
                  "Fields inside oneof '{$groupName}' cannot use '{$tok[1]}' label.",
                  $this->name,
                  $tok[2],
                  $tok[3],
               );
            }

            if ($tok[1] === 'map' && $next[0] === Lexer::T_SYMBOL && $next[1] === '<') {
               throw new Fault(
                  Kinds::InvalidField,
                  "Map fields are not allowed inside oneof '{$groupName}'.",
                  $this->name,
                  $tok[2],
                  $tok[3],
               );
            }
         }

         $Fields[] = $this->declare(oneof: $groupName, depth: $depth);
      }

      $this->expect(Lexer::T_SYMBOL, '}');

      if ($Fields === []) {
         throw new Fault(
            Kinds::InvalidField,
            "Oneof '{$groupName}' must contain at least one field.",
            $this->name,
            $nameTok[2],
            $nameTok[3],
         );
      }

      // :
      return new OneOf(
         name: $groupName,
         Fields: $Fields,
         line: $nameTok[2],
         column: $nameTok[3],
      );
   }

   /**
    * Parse a `map<K, V> <name> = <number> [options];` field.
    */
   private function map (int $depth): Map
   {
      $this->take(); // `map`
      $this->expect(Lexer::T_SYMBOL, '<');
      $keyTok = $this->name();
      $keyType = $keyTok[1];
      $this->expect(Lexer::T_SYMBOL, ',');
      $valueType = $this->qualify(allowLeadingDot: true);
      $this->expect(Lexer::T_SYMBOL, '>');

      $nameTok = $this->name();
      $this->expect(Lexer::T_SYMBOL, '=');
      $number = $this->tag();

      $deprecated = false;
      if ($this->match(Lexer::T_SYMBOL, '[')) {
         $optTok = $this->peek();
         [$packed, $deprecated] = $this->bracket($depth);
         if ($packed !== null) {
            throw new Fault(
               Kinds::InvalidOption,
               "Map field '{$nameTok[1]}' cannot specify [packed] option.",
               $this->name,
               $optTok[2],
               $optTok[3],
            );
         }
      }
      $this->expect(Lexer::T_SYMBOL, ';');

      // :
      return new Map(
         name: $nameTok[1],
         number: $number,
         keyType: $keyType,
         valueType: $valueType,
         deprecated: $deprecated,
         line: $nameTok[2],
         column: $nameTok[3],
      );
   }

   /**
    * Parse a singular, `repeated`, `optional`, or `oneof`-member field.
    */
   private function declare (null|string $oneof, int $depth): Field
   {
      $repeated = false;
      $optional = false;

      if ($oneof === null) {
         $tok = $this->peek();
         if ($tok[0] === Lexer::T_IDENT && ($tok[1] === 'repeated' || $tok[1] === 'optional')) {
            // ? Distinguish label from a 2-token `<type> <name> =` field where type is named `repeated`/`optional`
            $after = $this->peek(1);
            $after2 = $this->peek(2);
            $isTwoTokenField = $after[0] === Lexer::T_IDENT && $after2[0] === Lexer::T_SYMBOL && $after2[1] === '=';

            if ($isTwoTokenField === false) {
               if ($after[0] === Lexer::T_IDENT && $after[1] === 'group' && $after2[0] === Lexer::T_IDENT && $this->inspect(3)) {
                  throw new Fault(
                     Kinds::UnsupportedProto2,
                     'Proto2 `group` fields are not supported in Bootgly proto3.',
                     $this->name,
                     $after[2],
                     $after[3],
                  );
               }
               if ($after[0] === Lexer::T_IDENT && $after[1] === 'map' && $after2[0] === Lexer::T_SYMBOL && $after2[1] === '<') {
                  throw new Fault(
                     Kinds::InvalidField,
                     "Map fields cannot carry '{$tok[1]}' label.",
                     $this->name,
                     $tok[2],
                     $tok[3],
                  );
               }
               if (
                  $after[0] === Lexer::T_IDENT
                  && ($after[1] === 'repeated' || $after[1] === 'optional' || $after[1] === 'required')
                  && $after2[0] === Lexer::T_IDENT
                  && ($this->peek(3)[0] !== Lexer::T_SYMBOL || $this->peek(3)[1] !== '=')
               ) {
                  throw new Fault(
                     $after[1] === 'required' ? Kinds::UnsupportedProto2 : Kinds::InvalidField,
                     "Conflicting field labels '{$tok[1]}' and '{$after[1]}'.",
                     $this->name,
                     $after[2],
                     $after[3],
                  );
               }
               if ($after[0] !== Lexer::T_SYMBOL || $after[1] === '.') {
                  if ($tok[1] === 'repeated') {
                     $repeated = true;
                  }
                  else {
                     $optional = true;
                  }
                  $this->take();
               }
            }
         }
      }

      $type = $this->qualify(allowLeadingDot: true);
      $nameTok = $this->name();
      $this->expect(Lexer::T_SYMBOL, '=');
      $number = $this->tag();

      $packed = null;
      $deprecated = false;
      if ($this->match(Lexer::T_SYMBOL, '[')) {
         [$packed, $deprecated] = $this->bracket($depth);
      }

      $this->expect(Lexer::T_SYMBOL, ';');

      // :
      return new Field(
         name: $nameTok[1],
         number: $number,
         type: $type,
         repeated: $repeated,
         optional: $optional,
         packed: $packed,
         deprecated: $deprecated,
         oneof: $oneof,
         line: $nameTok[2],
         column: $nameTok[3],
      );
   }

   /**
    * Parse a `[opt = val, ...]` field or enum-value option list.
    *
    * @return array{0:null|bool,1:bool} `[packed, deprecated]`
    */
   private function bracket (int $depth): array
   {
      $this->expect(Lexer::T_SYMBOL, '[');
      $packed = null;
      $deprecated = false;

      if ($this->match(Lexer::T_SYMBOL, ']')) {
         $tok = $this->peek();
         throw new Fault(
            Kinds::Syntax,
            'Empty field option list `[]` is not allowed.',
            $this->name,
            $tok[2],
            $tok[3],
         );
      }

      // @@
      while (true) {
         $optTok = $this->peek();
         $optName = $this->label();
         $this->expect(Lexer::T_SYMBOL, '=');
         $valTok = $this->peek();
         $optVal = $this->read($depth);

         if ($optName === 'default') {
            throw new Fault(
               Kinds::UnsupportedProto2,
               'Explicit field `[default = ...]` option is a proto2 feature and is not supported in proto3.',
               $this->name,
               $optTok[2],
               $optTok[3],
            );
         }
         if ($optName === 'packed') {
            if (is_bool($optVal) === false) {
               throw new Fault(
                  Kinds::InvalidOption,
                  'Field option `packed` must be a boolean (`true` or `false`).',
                  $this->name,
                  $valTok[2],
                  $valTok[3],
               );
            }
            $packed = $optVal;
         }
         if ($optName === 'deprecated') {
            if (is_bool($optVal) === false) {
               throw new Fault(
                  Kinds::InvalidOption,
                  'Field option `deprecated` must be a boolean (`true` or `false`).',
                  $this->name,
                  $valTok[2],
                  $valTok[3],
               );
            }
            $deprecated = $optVal;
         }

         if ($this->match(Lexer::T_SYMBOL, ',')) {
            $this->take();
            continue;
         }

         break;
      }

      $this->expect(Lexer::T_SYMBOL, ']');

      // :
      return [$packed, $deprecated];
   }

   /**
    * Parse an `enum <Name> { ... }` declaration.
    */
   private function enumerate (string $scope, int $depth): Enumeration
   {
      $start = $this->take();
      if ($depth > $this->maxDepth) {
         throw new Fault(
            Kinds::DepthExceeded,
            "Enum nesting exceeds maximum depth of {$this->maxDepth}.",
            $this->name,
            $start[2],
            $start[3],
         );
      }

      $nameTok = $this->name();
      $enumName = $nameTok[1];
      $fullName = $scope !== '' ? "{$scope}.{$enumName}" : $enumName;

      $this->expect(Lexer::T_SYMBOL, '{');

      /** @var list<array{name:string,number:int}> $values */
      $values = [];
      $allowAlias = false;
      /** @var list<array{0:int,1:int}> $reservedNumbers */
      $reservedNumbers = [];
      /** @var list<string> $reservedNames */
      $reservedNames = [];

      // @@
      while ($this->match(Lexer::T_SYMBOL, '}') === false) {
         $tok = $this->peek();
         if ($tok[0] === Lexer::T_EOF) {
            throw new Fault(
               Kinds::Syntax,
               "Unterminated enum '{$enumName}' (missing '}').",
               $this->name,
               $start[2],
               $start[3],
            );
         }

         if ($tok[0] === Lexer::T_SYMBOL && $tok[1] === ';') {
            $this->take();
            continue;
         }

         if ($tok[0] === Lexer::T_IDENT) {
            $next = $this->peek(1);
            $next2 = $this->peek(2);

            if (
               $tok[1] === 'option'
               && (
                  ($next[0] === Lexer::T_SYMBOL && $next[1] === '(')
                  || ($next[0] === Lexer::T_IDENT && ($next2[1] === '=' || $next2[1] === '.'))
               )
            ) {
               [$optName, $optValue, $optLine, $optCol] = $this->configure($depth);
               if ($optName === 'allow_alias') {
                  if (is_bool($optValue) === false) {
                     throw new Fault(
                        Kinds::InvalidOption,
                        'Enum option `allow_alias` must be a boolean.',
                        $this->name,
                        $optLine,
                        $optCol,
                     );
                  }
                  $allowAlias = $optValue;
               }
               continue;
            }

            if (
               $tok[1] === 'reserved'
               && ($next[0] === Lexer::T_INT || $next[0] === Lexer::T_STRING || ($next[0] === Lexer::T_SYMBOL && $next[1] === '-'))
            ) {
               [$nums, $names] = $this->reserve(enumMode: true);
               foreach ($nums as $range) {
                  $reservedNumbers[] = $range;
               }
               foreach ($names as $rName) {
                  $reservedNames[] = $rName;
               }
               continue;
            }
         }

         // # Enum value entry: `<IDENT> = [-] <INT> [options] ;`
         $valName = $this->name();
         $this->expect(Lexer::T_SYMBOL, '=');
         $negative = false;
         if ($this->match(Lexer::T_SYMBOL, '-')) {
            $negative = true;
            $this->take();
         }
         $numTok = $this->peek();
         if ($numTok[0] !== Lexer::T_INT) {
            throw new Fault(
               Kinds::InvalidEnum,
               "Expected integer value for enum entry '{$valName[1]}'.",
               $this->name,
               $numTok[2],
               $numTok[3],
            );
         }
         $this->take();
         $numVal = $this->decode($numTok[1], $negative, $numTok[2], $numTok[3], Kinds::InvalidEnum);
         if ($numVal < self::INT32_MIN || $numVal > self::INT32_MAX) {
            throw new Fault(
               Kinds::InvalidEnum,
               "Enum value '{$valName[1]}' ({$numVal}) exceeds signed 32-bit int32 range.",
               $this->name,
               $numTok[2],
               $numTok[3],
            );
         }

         if ($this->match(Lexer::T_SYMBOL, '[')) {
            $this->bracket($depth);
         }
         $this->expect(Lexer::T_SYMBOL, ';');

         $values[] = ['name' => $valName[1], 'number' => $numVal];
      }

      $this->expect(Lexer::T_SYMBOL, '}');

      if ($values === []) {
         throw new Fault(
            Kinds::InvalidEnum,
            "Enum '{$enumName}' must contain at least one value.",
            $this->name,
            $nameTok[2],
            $nameTok[3],
         );
      }

      // :
      return new Enumeration(
         name: $enumName,
         fullName: $fullName,
         values: $values,
         allowAlias: $allowAlias,
         reservedNumbers: $reservedNumbers,
         reservedNames: $reservedNames,
         line: $nameTok[2],
         column: $nameTok[3],
      );
   }

   /**
    * Parse a `reserved` ranges or field-names statement.
    *
    * @return array{0:list<array{0:int,1:int}>,1:list<string>}
    */
   private function reserve (bool $enumMode): array
   {
      $this->take(); // `reserved`
      $min = $enumMode ? self::INT32_MIN : 1;
      $max = $enumMode ? self::INT32_MAX : self::FIELD_MAX;

      /** @var list<array{0:int,1:int}> $numbers */
      $numbers = [];
      /** @var list<string> $names */
      $names = [];

      $first = $this->peek();

      // # Reserved names (`reserved "foo", "bar";`)
      if ($first[0] === Lexer::T_STRING) {
         while (true) {
            $tok = $this->peek();
            if ($tok[0] !== Lexer::T_STRING) {
               throw new Fault(
                  Kinds::Syntax,
                  'Expected string literal in `reserved` names list (cannot mix names and numbers).',
                  $this->name,
                  $tok[2],
                  $tok[3],
               );
            }
            $names[] = $this->quote();
            if ($this->match(Lexer::T_SYMBOL, ',')) {
               $this->take();
               continue;
            }
            break;
         }
         $this->expect(Lexer::T_SYMBOL, ';');

         return [$numbers, $names];
      }

      // # Reserved numbers/ranges (`reserved 2, 15, 9 to 11, 40 to max;`)
      while (true) {
         $negStart = $this->negate($enumMode, 'Negative field numbers are not allowed in message `reserved` statements.');

         $startTok = $this->peek();
         if ($startTok[0] !== Lexer::T_INT) {
            throw new Fault(
               Kinds::Syntax,
               'Expected integer in `reserved` range (cannot mix numbers and names).',
               $this->name,
               $startTok[2],
               $startTok[3],
            );
         }
         $this->take();
         $from = $this->decode(
            $startTok[1],
            $negStart,
            $startTok[2],
            $startTok[3],
            $enumMode ? Kinds::InvalidEnum : Kinds::InvalidField,
         );
         if ($from < $min || $from > $max) {
            throw new Fault(
               $enumMode ? Kinds::InvalidEnum : Kinds::InvalidField,
               "Reserved number {$from} is outside valid range {$min}..{$max}.",
               $this->name,
               $startTok[2],
               $startTok[3],
            );
         }

         $to = $from;
         if ($this->match(Lexer::T_IDENT, 'to')) {
            $this->take();
            if ($this->match(Lexer::T_IDENT, 'max')) {
               $this->take();
               $to = $max;
            }
            else {
               $negEnd = $this->negate($enumMode, 'Negative end bound is not allowed in message `reserved` range.');
               $endTok = $this->peek();
               if ($endTok[0] !== Lexer::T_INT) {
                  throw new Fault(
                     Kinds::Syntax,
                     'Expected integer or `max` after `to` in `reserved` range.',
                     $this->name,
                     $endTok[2],
                     $endTok[3],
                  );
               }
               $this->take();
               $to = $this->decode(
                  $endTok[1],
                  $negEnd,
                  $endTok[2],
                  $endTok[3],
                  $enumMode ? Kinds::InvalidEnum : Kinds::InvalidField,
               );
               if ($to < $min || $to > $max || $to < $from) {
                  throw new Fault(
                     $enumMode ? Kinds::InvalidEnum : Kinds::InvalidField,
                     "Invalid reserved range {$from} to {$to}.",
                     $this->name,
                     $endTok[2],
                     $endTok[3],
                  );
               }
            }
         }

         $numbers[] = [$from, $to];

         if ($this->match(Lexer::T_SYMBOL, ',')) {
            $this->take();
            continue;
         }

         break;
      }

      $this->expect(Lexer::T_SYMBOL, ';');

      // :
      return [$numbers, $names];
   }

   /**
    * Consume an optional leading `-` token inside `reserved`, forbidding
    * negative bounds outside `enum` mode.
    */
   private function negate (bool $enumMode, string $message): bool
   {
      if ($this->match(Lexer::T_SYMBOL, '-') === false) {
         return false;
      }
      if ($enumMode === false) {
         $t = $this->peek();
         throw new Fault(
            Kinds::InvalidField,
            $message,
            $this->name,
            $t[2],
            $t[3],
         );
      }

      $this->take();

      // :
      return true;
   }

   /**
    * Parse a `service <Name> { rpc ... }` declaration.
    */
   private function serve (string $package): Service
   {
      $start = $this->take(); // `service`
      $nameTok = $this->name();
      $serviceName = $nameTok[1];
      $fullName = $package !== '' ? "{$package}.{$serviceName}" : $serviceName;

      $this->expect(Lexer::T_SYMBOL, '{');

      /** @var list<Method> $Methods */
      $Methods = [];

      // @@
      while ($this->match(Lexer::T_SYMBOL, '}') === false) {
         $tok = $this->peek();
         if ($tok[0] === Lexer::T_EOF) {
            throw new Fault(
               Kinds::Syntax,
               "Unterminated service '{$serviceName}' (missing '}').",
               $this->name,
               $start[2],
               $start[3],
            );
         }

         if ($tok[0] === Lexer::T_SYMBOL && $tok[1] === ';') {
            $this->take();
            continue;
         }

         if ($tok[0] === Lexer::T_IDENT && $tok[1] === 'option') {
            $this->configure(1);
            continue;
         }

         if ($tok[0] === Lexer::T_IDENT && $tok[1] === 'rpc') {
            $Methods[] = $this->bind();
            continue;
         }

         throw new Fault(
            Kinds::Syntax,
            "Unexpected token '{$tok[1]}' inside service '{$serviceName}'.",
            $this->name,
            $tok[2],
            $tok[3],
         );
      }

      $this->expect(Lexer::T_SYMBOL, '}');

      // :
      return new Service(
         name: $serviceName,
         fullName: $fullName,
         Methods: $Methods,
         line: $nameTok[2],
         column: $nameTok[3],
      );
   }

   /**
    * Parse a single `rpc <Name> ([stream] Req) returns ([stream] Res) (;|{...})`.
    */
   private function bind (): Method
   {
      $this->take(); // `rpc`
      $nameTok = $this->name();

      // @ Request signature
      $this->expect(Lexer::T_SYMBOL, '(');
      $clientStreaming = false;
      if (
         $this->match(Lexer::T_IDENT, 'stream')
         && $this->peek(1)[1] !== ')'
      ) {
         $clientStreaming = true;
         $this->take();
      }
      $requestType = $this->qualify(allowLeadingDot: true);
      $this->expect(Lexer::T_SYMBOL, ')');

      // @ `returns`
      $retTok = $this->name();
      if ($retTok[1] !== 'returns') {
         throw new Fault(
            Kinds::Syntax,
            "Expected 'returns' in RPC '{$nameTok[1]}', got '{$retTok[1]}'.",
            $this->name,
            $retTok[2],
            $retTok[3],
         );
      }

      // @ Response signature
      $this->expect(Lexer::T_SYMBOL, '(');
      $serverStreaming = false;
      if (
         $this->match(Lexer::T_IDENT, 'stream')
         && $this->peek(1)[1] !== ')'
      ) {
         $serverStreaming = true;
         $this->take();
      }
      $responseType = $this->qualify(allowLeadingDot: true);
      $this->expect(Lexer::T_SYMBOL, ')');

      // @ Body (`;` or `{ option ...; }`)
      $deprecated = false;
      if ($this->match(Lexer::T_SYMBOL, '{')) {
         $blockStart = $this->take();
         while ($this->match(Lexer::T_SYMBOL, '}') === false) {
            $t = $this->peek();
            if ($t[0] === Lexer::T_EOF) {
               throw new Fault(
                  Kinds::Syntax,
                  "Unterminated RPC option block in '{$nameTok[1]}'.",
                  $this->name,
                  $blockStart[2],
                  $blockStart[3],
               );
            }
            if ($t[0] === Lexer::T_SYMBOL && $t[1] === ';') {
               $this->take();
               continue;
            }
            if ($t[0] === Lexer::T_IDENT && $t[1] === 'option') {
               [$optName, $optVal, $optLine, $optCol] = $this->configure(2);
               if ($optName === 'deprecated') {
                  if (is_bool($optVal) === false) {
                     throw new Fault(
                        Kinds::InvalidOption,
                        'RPC option `deprecated` must be a boolean.',
                        $this->name,
                        $optLine,
                        $optCol,
                     );
                  }
                  $deprecated = $optVal;
               }
               continue;
            }
            throw new Fault(
               Kinds::Syntax,
               "Unexpected token '{$t[1]}' inside RPC '{$nameTok[1]}' option block.",
               $this->name,
               $t[2],
               $t[3],
            );
         }
         $this->expect(Lexer::T_SYMBOL, '}');
      }
      else {
         $this->expect(Lexer::T_SYMBOL, ';');
      }

      // :
      return new Method(
         name: $nameTok[1],
         requestType: $requestType,
         clientStreaming: $clientStreaming,
         responseType: $responseType,
         serverStreaming: $serverStreaming,
         deprecated: $deprecated,
         line: $nameTok[2],
         column: $nameTok[3],
      );
   }

   /**
    * Parse and validate a proto3 field tag number (`1..536870911`, excluding `19000..19999`).
    */
   private function tag (): int
   {
      $tok = $this->peek();
      if ($tok[0] !== Lexer::T_INT) {
         throw new Fault(
            Kinds::InvalidField,
            "Expected positive integer field number, got '{$tok[1]}'.",
            $this->name,
            $tok[2],
            $tok[3],
         );
      }
      $this->take();
      $number = $this->decode($tok[1], false, $tok[2], $tok[3], Kinds::InvalidField);

      if ($number < 1 || $number > self::FIELD_MAX) {
         throw new Fault(
            Kinds::InvalidField,
            "Field number {$number} is outside valid range 1..536870911.",
            $this->name,
            $tok[2],
            $tok[3],
         );
      }
      if ($number >= self::RESERVED_MIN && $number <= self::RESERVED_MAX) {
         throw new Fault(
            Kinds::InvalidField,
            "Field number {$number} falls in the protobuf reserved range 19000..19999.",
            $this->name,
            $tok[2],
            $tok[3],
         );
      }

      // :
      return $number;
   }

   /**
    * Parse a dot-qualified proto identifier (`[.]ident(.ident)*`).
    */
   private function qualify (bool $allowLeadingDot): string
   {
      $out = '';
      if ($allowLeadingDot && $this->match(Lexer::T_SYMBOL, '.')) {
         $this->take();
         $out = '.';
      }

      $first = $this->name();
      $out .= $first[1];

      // @@
      while ($this->match(Lexer::T_SYMBOL, '.')) {
         $this->take();
         $part = $this->name();
         $out .= ".{$part[1]}";
      }

      // :
      return $out;
   }

   /**
    * Read one or more adjacent string literals and concatenate them per proto3 grammar.
    */
   private function quote (): string
   {
      $tok = $this->peek();
      if ($tok[0] !== Lexer::T_STRING) {
         throw new Fault(
            Kinds::Syntax,
            "Expected string literal, got '{$tok[1]}'.",
            $this->name,
            $tok[2],
            $tok[3],
         );
      }

      $out = $this->take()[1];
      while ($this->peek()[0] === Lexer::T_STRING) {
         $out .= $this->take()[1];
      }

      // :
      return $out;
   }

   /**
    * Validate `option php_namespace = "...";` syntax and reserved PHP keywords
    * strictly during parsing so `proto check` and `proto generate` enforce the
    * exact same contract.
    */
   private function verify (string $namespace, int $line, int $column): void
   {
      if ($namespace === '') {
         throw new Fault(
            Kinds::InvalidOption,
            'Option `php_namespace` cannot be empty.',
            $this->name,
            $line,
            $column,
         );
      }
      if ($namespace[0] === '\\' || $namespace[strlen($namespace) - 1] === '\\') {
         throw new Fault(
            Kinds::InvalidIdentifier,
            "Invalid `php_namespace` '{$namespace}': must not start or end with backslash.",
            $this->name,
            $line,
            $column,
         );
      }

      foreach (explode('\\', $namespace) as $segment) {
         if ($segment === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $segment) !== 1) {
            throw new Fault(
               Kinds::InvalidIdentifier,
               "Invalid `php_namespace` segment '{$segment}' in '{$namespace}'.",
               $this->name,
               $line,
               $column,
            );
         }
         if (isSet(self::PHP_KEYWORDS[strtolower($segment)])) {
            throw new Fault(
               Kinds::InvalidIdentifier,
               "Option `php_namespace` segment '{$segment}' in '{$namespace}' is a reserved PHP keyword.",
               $this->name,
               $line,
               $column,
            );
         }
      }
   }

   /**
    * Convert a validated unsigned integer token (decimal, hex, or octal) with
    * optional sign to a PHP `int`, rejecting overflow cleanly.
    */
   private function decode (
      string $raw,
      bool $negative,
      int $line,
      int $column,
      Kinds $Kind = Kinds::Syntax,
   ): int
   {
      if ($raw === '0') {
         return 0;
      }

      if (str_starts_with($raw, '0x') || str_starts_with($raw, '0X')) {
         $hex = substr($raw, 2);
         if (strlen($hex) > 16) {
            throw new Fault($Kind, "Integer literal '{$raw}' overflows 64-bit range.", $this->name, $line, $column);
         }
         $val = hexdec($hex);
         if (is_int($val) === false) {
            throw new Fault($Kind, "Integer literal '{$raw}' exceeds signed 64-bit int range.", $this->name, $line, $column);
         }

         return $negative ? -$val : $val;
      }

      if (strlen($raw) > 1 && $raw[0] === '0') {
         $val = octdec($raw);
         if (is_int($val) === false) {
            throw new Fault($Kind, "Octal integer literal '{$raw}' exceeds signed 64-bit int range.", $this->name, $line, $column);
         }

         return $negative ? -$val : $val;
      }

      $signed = $negative ? "-{$raw}" : $raw;
      $intVal = (int) $signed;
      if ((string) $intVal !== $signed) {
         throw new Fault($Kind, "Integer literal '{$signed}' exceeds signed 64-bit int range.", $this->name, $line, $column);
      }

      // :
      return $intVal;
   }

   /**
    * Consume and return an identifier token.
    *
    * @return array{0:int,1:string,2:int,3:int}
    */
   private function name (): array
   {
      $tok = $this->peek();
      if ($tok[0] !== Lexer::T_IDENT) {
         throw new Fault(
            Kinds::Syntax,
            "Expected identifier, got '{$tok[1]}'.",
            $this->name,
            $tok[2],
            $tok[3],
         );
      }

      // :
      return $this->take();
   }

   /**
    * Assert and consume a token matching `$kind` (and optional exact `$value`).
    *
    * @return array{0:int,1:string,2:int,3:int}
    */
   private function expect (int $kind, null|string $value = null): array
   {
      $tok = $this->peek();
      if ($tok[0] !== $kind || ($value !== null && $tok[1] !== $value)) {
         $expected = $value ?? "token#{$kind}";
         $got = $tok[0] === Lexer::T_EOF ? 'EOF' : "'{$tok[1]}'";
         throw new Fault(
            Kinds::Syntax,
            "Expected '{$expected}', got {$got}.",
            $this->name,
            $tok[2],
            $tok[3],
         );
      }

      // :
      return $this->take();
   }

   /**
    * Check whether the current token matches `$kind` and optional `$value`.
    */
   private function match (int $kind, null|string $value = null): bool
   {
      $pos = $this->index;

      // :
      return $this->kinds[$pos] === $kind
         && ($value === null || $this->values[$pos] === $value);
   }

   /**
    * Peek at the token `$offset` positions ahead without consuming it.
    *
    * @return array{0:int,1:string,2:int,3:int}
    */
   private function peek (int $offset = 0): array
   {
      $pos = $this->index + $offset;
      if ($pos >= $this->count) {
         $pos = $this->count - 1;
      }

      // :
      return [
         $this->kinds[$pos],
         $this->values[$pos],
         $this->lines[$pos],
         $this->columns[$pos],
      ];
   }

   /**
    * Consume and return the current token.
    *
    * @return array{0:int,1:string,2:int,3:int}
    */
   private function take (): array
   {
      $pos = $this->index;
      if ($this->index < $this->count - 1) {
         $this->index++;
      }

      // :
      return [
         $this->kinds[$pos],
         $this->values[$pos],
         $this->lines[$pos],
         $this->columns[$pos],
      ];
   }

   /**
    * Look ahead from `=` at `$offset` to tell whether a `group <Name> = <int> [opts] {`
    * proto2 group block follows (as opposed to a normal proto3 field of type `group`).
    */
   private function inspect (int $offset): bool
   {
      $eq = $this->peek($offset);
      $num = $this->peek($offset + 1);
      if ($eq[0] !== Lexer::T_SYMBOL || $eq[1] !== '=' || $num[0] !== Lexer::T_INT) {
         return false;
      }

      $pos = $offset + 2;
      $after = $this->peek($pos);
      if ($after[0] === Lexer::T_SYMBOL && $after[1] === '{') {
         return true;
      }

      if ($after[0] === Lexer::T_SYMBOL && $after[1] === '[') {
         $depth = 0;
         while (true) {
            $t = $this->peek($pos);
            if ($t[0] === Lexer::T_EOF) {
               return false;
            }
            if ($t[0] === Lexer::T_SYMBOL && $t[1] === '[') {
               $depth++;
            }
            else if ($t[0] === Lexer::T_SYMBOL && $t[1] === ']') {
               $depth--;
               if ($depth === 0) {
                  $pos++;
                  break;
               }
            }
            $pos++;
         }
         $post = $this->peek($pos);

         return $post[0] === Lexer::T_SYMBOL && $post[1] === '{';
      }

      // :
      return false;
   }

   /**
    * Look ahead from `extend` at offset `0` to tell whether a proto2
    * `extend [.]ident(.ident)* {` block follows (vs a dotted field type like
    * `extend.Foo f = 1;`).
    */
   private function extend (): bool
   {
      $pos = 1;
      if ($this->peek($pos)[0] === Lexer::T_SYMBOL && $this->peek($pos)[1] === '.') {
         $pos++;
      }
      if ($this->peek($pos)[0] !== Lexer::T_IDENT) {
         return false;
      }
      $pos++;
      while (
         $this->peek($pos)[0] === Lexer::T_SYMBOL
         && $this->peek($pos)[1] === '.'
         && $this->peek($pos + 1)[0] === Lexer::T_IDENT
      ) {
         $pos += 2;
      }

      $after = $this->peek($pos);

      // :
      return $after[0] === Lexer::T_SYMBOL && $after[1] === '{';
   }
}
