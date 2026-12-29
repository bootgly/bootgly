<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Syntax\Relaxations;


use const T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG;
use const T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG;
use const T_ATTRIBUTE;
use const T_CATCH;
use const T_CLASS;
use const T_COMMENT;
use const T_CONST;
use const T_CONSTANT_ENCAPSED_STRING;
use const T_CURLY_OPEN;
use const T_DECLARE;
use const T_DNUMBER;
use const T_DOC_COMMENT;
use const T_DOLLAR_OPEN_CURLY_BRACES;
use const T_ELLIPSIS;
use const T_ELSEIF;
use const T_ENUM;
use const T_EXTENDS;
use const T_FOR;
use const T_FOREACH;
use const T_FUNCTION;
use const T_IF;
use const T_INTERFACE;
use const T_LNUMBER;
use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_NAME_RELATIVE;
use const T_NEW;
use const T_NULLSAFE_OBJECT_OPERATOR;
use const T_OBJECT_OPERATOR;
use const T_PAAMAYIM_NEKUDOTAYIM;
use const T_READONLY;
use const T_STATIC;
use const T_STRING;
use const T_SWITCH;
use const T_TRAIT;
use const T_USE;
use const T_VARIABLE;
use const T_WHILE;
use const T_WHITESPACE;
use function array_pop;
use function array_slice;
use function array_values;
use function count;
use function file_get_contents;
use function is_array;
use function ltrim;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strcasecmp;
use function stripos;
use function strrpos;
use function strtolower;
use function substr;
use function token_get_all;

use Bootgly\ABI\Syntax\Analyzers;
use Bootgly\ABI\Syntax\Analyzers\Issue;
use Bootgly\ABI\Syntax\Analyzers\Result;
use Bootgly\ABI\Syntax\Relaxations\Analyzer\Context;
use Bootgly\ABI\Syntax\Relaxations\Analyzer\Entry;
use Bootgly\ABI\Syntax\Relaxations\Analyzer\Expression;
use Bootgly\ABI\Syntax\Relaxations\Analyzer\Index;


/**
 * Pass 2 call-site analyzer for `Rules::Relaxations`: checks every static
 * `new X(...)`, anonymous subclass `new class (...) extends X`, trait consumer
 * and static call `X::method(...)` against the declaration `Index` built in
 * Pass 1.
 *
 * Passing the exact static secure default explicitly (`anonymous: false`,
 * `origins: []`, `array()`, `self::DEFAULT`, `Driver::class`) passes; passing
 * any non-default literal, dynamic expression (`static::CONST`, `$var`, calls)
 * or unpacked argument (`...$args`) reports an issue whose symbol is the
 * parameter name so a `Rules::Relaxations` `Exemption` in `bootgly.Lint.php`
 * waives it with a recorded reason.
 *
 * Dynamic dispatch that cannot be attributed statically (`new $class(...)`,
 * `$object->method(...)`, first-class callables `X::method(...)`) is out of
 * scope and not reported.
 */
class Analyzer extends Analyzers
{
   // * Config
   /** Pass 1 declaration index of `#[Relaxation]` parameters */
   public readonly Index $Index;


   /**
    * @param null|Index $Index Optional pre-built declaration index
    */
   public function __construct (null|Index $Index = null)
   {
      // * Config
      $this->Index = $Index ?? new Index;
   }

   /**
    * Run Pass 1 (two-stage fixpoint scan) over the given PHP files to index
    * `#[Relaxation]` declarations, class inheritance and trait usage edges.
    *
    * @param array<int,string> $files Absolute paths to PHP files
    *
    * @return int Total number of indexed `#[Relaxation]` parameters
    */
   public function index (array $files): int
   {
      return $this->Index->index($files);
   }

   /**
    * Analyze one PHP file for unexempted security-relaxation arguments.
    *
    * @param string $file Absolute path to the PHP file
    *
    * @return Result
    */
   public function analyze (string $file): Result
   {
      $source = file_get_contents($file);
      if ($source === false) {
         return new Result(file: $file, source: '', issues: []);
      }

      // ? Refuse to pass in silence when no #[Relaxation] declarations were indexed
      if ($this->Index->count === 0) {
         return new Result(
            file: $file,
            source: $source,
            issues: [],
            notice: 'No #[Relaxation] declarations were indexed — refusing to analyze in silence'
         );
      }

      // ? Fast path: no `new`/`::` or no mention of any indexed target short name
      if (stripos($source, 'new') === false && str_contains($source, '::') === false) {
         return new Result(file: $file, source: $source, issues: []);
      }
      if ($this->match($source) === false) {
         return new Result(file: $file, source: $source, issues: []);
      }

      $tokens = token_get_all($source);
      $count = count($tokens);
      $Context = new Context($tokens);
      [$localParents, $localMethods, $localTraits, $localAliases, $localExcluded] = $this->map($tokens, $count, $Context);

      /** @var array<int,Issue> $Issues */
      $Issues = [];

      // ! Track enclosing class and parent for `self`, `static`, `parent`;
      //   each class-like declaration (including anonymous subclasses via synthetic
      //   `__anon_<brace>` keys) registers its exact opening `{` token index
      /** @var array<int,array{fqcn:string,parent:null|string,isTrait:bool}> $pending */
      $pending = [];
      /** @var array<int,null|array{fqcn:string,parent:null|string,isTrait:bool}> $frames */
      $frames = [];
      /** @var array<int,array{fqcn:string,parent:null|string,isTrait:bool}> $classes */
      $classes = [];

      // @@
      for ($i = 0; $i < $count; $i++) {
         $token = $tokens[$i];

         if (is_array($token) === false) {
            if ($token === '{') {
               $classMeta = $pending[$i] ?? null;
               unset($pending[$i]);
               $frames[] = $classMeta;
               if ($classMeta !== null) {
                  $classes[] = $classMeta;
               }
            }
            else if ($token === '}') {
               $closed = array_pop($frames);
               if ($closed !== null) {
                  array_pop($classes);
               }
            }
            continue;
         }

         if ($token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
            $frames[] = null;
            continue;
         }

         // @ Class-like declaration (for `self`/`static`/`parent` resolution)
         if ($token[0] === T_CLASS || $token[0] === T_INTERFACE || $token[0] === T_TRAIT || $token[0] === T_ENUM) {
            if ($this->guard($tokens, $i, $count) === false) {
               continue;
            }

            $next = $this->advance($tokens, $i, $count);
            $named = $tokens[$next] ?? null;
            $fqcn = null;
            $scanFrom = $i;
            if (is_array($named) && $named[0] === T_STRING) {
               $fqcn = $Context->qualify($named[1], $i);
               $scanFrom = $next;
            }
            $parent = $this->inherit($tokens, $scanFrom, $count, $Context);
            $brace = $this->open($tokens, $scanFrom, $count);
            if ($brace !== -1) {
               $pending[$brace] = [
                  'fqcn'    => $fqcn ?? "__anon_{$brace}",
                  'parent'  => $parent,
                  'isTrait' => $token[0] === T_TRAIT,
               ];
            }
            continue;
         }

         $current = $classes !== [] ? $classes[count($classes) - 1] : null;
         $currentClass = $current['fqcn'] ?? null;
         $currentParent = $current['parent'] ?? null;
         $inTrait = $current['isTrait'] ?? false;

         // @ `new ClassName(...)` and `new class (...) extends Parent`
         if ($token[0] === T_NEW) {
            $cursor = $this->advance($tokens, $i, $count);
            if ($cursor === -1) {
               continue;
            }

            // ! Skip PHP 8.3+ attributes and `readonly` on anonymous classes
            while ($cursor !== -1) {
               $candidate = $tokens[$cursor] ?? null;
               if (is_array($candidate) === false || ($candidate[0] !== T_ATTRIBUTE && $candidate[0] !== T_READONLY)) {
                  break;
               }
               if ($candidate[0] === T_ATTRIBUTE) {
                  $cursor = $this->close($tokens, $cursor, $count);
               }
               $cursor = $this->advance($tokens, $cursor, $count);
            }
            $targetToken = $tokens[$cursor] ?? null;
            if ($cursor === -1 || $targetToken === null) {
               continue;
            }

            // # Anonymous class `new class (...) extends Base { ... }` or `new class (...) { use Trait; }` (R2S-04)
            if (is_array($targetToken) && $targetToken[0] === T_CLASS) {
               $afterClass = $this->advance($tokens, $cursor, $count);
               if ($afterClass === -1 || ($tokens[$afterClass] ?? null) !== '(') {
                  continue;
               }
               $close = $this->pair($tokens, $afterClass, $count);
               if ($close === -1) {
                  continue;
               }
               $brace = $this->open($tokens, $close, $count);
               if ($brace === -1) {
                  continue;
               }
               $anonKey = "__anon_{$brace}";
               $base = $this->inherit($tokens, $close, $count, $Context);
               $Entries = $this->Index->find(
                  $anonKey,
                  '__construct',
                  $localParents,
                  $localMethods,
                  $localTraits,
                  $localAliases,
                  $localExcluded
               );
               if ($Entries !== []) {
                  $baseEntries = $base !== null
                     ? $this->Index->find($base, '__construct', $localParents, $localMethods, $localTraits, $localAliases, $localExcluded)
                     : [];
                  $ownerLabel = ($base !== null && $baseEntries !== []
                     && $baseEntries[0]->class === $Entries[0]->class
                     && $baseEntries[0]->method === $Entries[0]->method)
                     ? $base
                     : $anonKey;
                  $this->inspect(
                     $tokens,
                     $afterClass,
                     $close,
                     $Context,
                     $Entries,
                     $ownerLabel,
                     '__construct',
                     $currentClass,
                     $currentParent,
                     $Issues
                  );
               }
               continue;
            }

            // # Named or parenthesized static instantiation `new X(...)` / `new (X::class)(...)` / `new ('FQN')(...)`
            $targets = [];
            $afterTarget = $cursor;
            if ($targetToken === '(') {
               $closeExpr = $this->pair($tokens, $cursor, $count);
               if ($closeExpr === -1) {
                  continue;
               }
               $targets = $this->unwrap(
                  $tokens,
                  $cursor,
                  $closeExpr,
                  $Context,
                  $currentClass,
                  $currentParent,
                  $inTrait,
                  $localParents,
                  $localTraits,
                  '__construct',
                  $localMethods
               );
               $afterTarget = $closeExpr;
            }
            else {
               $targets = $this->target(
                  $targetToken,
                  $Context,
                  $cursor,
                  $currentClass,
                  $currentParent,
                  $inTrait,
                  $localParents,
                  $localTraits,
                  '__construct',
                  $localMethods
               );
            }
            if ($targets === []) {
               continue;
            }
            $open = $this->advance($tokens, $afterTarget, $count);
            if ($open === -1 || ($tokens[$open] ?? null) !== '(') {
               continue;
            }
            $close = $this->pair($tokens, $open, $count);
            if ($close === -1) {
               continue;
            }

            $this->dispatch(
               $tokens,
               $open,
               $close,
               $Context,
               $targets,
               '__construct',
               $currentClass,
               $currentParent,
               $localParents,
               $localMethods,
               $localTraits,
               $localAliases,
               $localExcluded,
               $Issues
            );
            continue;
         }

         // @ Static method call `ClassName::method(...)` or `(ClassName::class)::method(...)` / `('FQN')::method(...)`
         if ($token[0] === T_PAAMAYIM_NEKUDOTAYIM) {
            $left = $this->rewind($tokens, $i);
            $leftToken = $tokens[$left] ?? null;
            if ($left === -1 || $leftToken === null) {
               continue;
            }

            $right = $this->advance($tokens, $i, $count);
            $methodToken = $tokens[$right] ?? null;
            if ($right === -1 || is_array($methodToken) === false || $methodToken[0] === T_VARIABLE) {
               continue;
            }

            $open = $this->advance($tokens, $right, $count);
            if ($open === -1 || ($tokens[$open] ?? null) !== '(') {
               continue;
            }
            $close = $this->pair($tokens, $open, $count);
            if ($close === -1) {
               continue;
            }

            $targets = [];
            if ($leftToken === ')') {
               $openExpr = $this->unwind($tokens, $left);
               if ($openExpr === -1) {
                  continue;
               }
               $beforeOpen = $this->rewind($tokens, $openExpr);
               $beforeOpenToken = $tokens[$beforeOpen] ?? null;
               // ? Reject `foo()::bar()`, `$obj->m()::bar()`, `$a[0]::bar()`, `$o->{$p}::bar()`,
               //   while allowing statement boundaries after control headers (`if (...) (X::class)::m()`)
               //   and statement blocks (`if (...) {} (X::class)::m()`) (SC-3).
               if ($beforeOpen !== -1) {
                  $reject = false;
                  if ($beforeOpenToken === ']') {
                     $reject = true;
                  }
                  else if ($beforeOpenToken === ')') {
                     $prevOpen = $this->unwind($tokens, $beforeOpen);
                     $beforePrev = $prevOpen !== -1 ? $this->rewind($tokens, $prevOpen) : -1;
                     $beforePrevToken = $tokens[$beforePrev] ?? null;
                     $isControlHeader = is_array($beforePrevToken) && (
                        $beforePrevToken[0] === T_IF
                        || $beforePrevToken[0] === T_ELSEIF
                        || $beforePrevToken[0] === T_WHILE
                        || $beforePrevToken[0] === T_FOR
                        || $beforePrevToken[0] === T_FOREACH
                        || $beforePrevToken[0] === T_SWITCH
                        || $beforePrevToken[0] === T_CATCH
                        || $beforePrevToken[0] === T_DECLARE
                     );
                     $reject = $isControlHeader === false;
                  }
                  else if ($beforeOpenToken === '}') {
                     $prevBrace = $this->retract($tokens, $beforeOpen);
                     $beforeBrace = $prevBrace !== -1 ? $this->rewind($tokens, $prevBrace) : -1;
                     $beforeBraceToken = $tokens[$beforeBrace] ?? null;
                     $reject = $beforeBraceToken === '$'
                        || (is_array($beforeBraceToken) && (
                           $beforeBraceToken[0] === T_OBJECT_OPERATOR
                           || $beforeBraceToken[0] === T_NULLSAFE_OBJECT_OPERATOR
                           || $beforeBraceToken[0] === T_PAAMAYIM_NEKUDOTAYIM
                        ));
                  }
                  else if (is_array($beforeOpenToken) && (
                     $beforeOpenToken[0] === T_STRING
                     || $beforeOpenToken[0] === T_VARIABLE
                     || $beforeOpenToken[0] === T_OBJECT_OPERATOR
                     || $beforeOpenToken[0] === T_NULLSAFE_OBJECT_OPERATOR
                     || $beforeOpenToken[0] === T_PAAMAYIM_NEKUDOTAYIM
                  )) {
                     $reject = true;
                  }
                  if ($reject) {
                     continue;
                  }
               }
               $targets = $this->unwrap(
                  $tokens,
                  $openExpr,
                  $left,
                  $Context,
                  $currentClass,
                  $currentParent,
                  $inTrait,
                  $localParents,
                  $localTraits,
                  $methodToken[1],
                  $localMethods
               );
            }
            else {
               // ? `$this->prop::method()` is dynamic
               $beforeLeft = $this->rewind($tokens, $left);
               $beforeToken = $tokens[$beforeLeft] ?? null;
               if ($beforeLeft !== -1 && is_array($beforeToken)
                  && ($beforeToken[0] === T_OBJECT_OPERATOR
                     || $beforeToken[0] === T_NULLSAFE_OBJECT_OPERATOR
                     || $beforeToken[0] === T_PAAMAYIM_NEKUDOTAYIM)
               ) {
                  continue;
               }

               $targets = $this->target(
                  $leftToken,
                  $Context,
                  $left,
                  $currentClass,
                  $currentParent,
                  $inTrait,
                  $localParents,
                  $localTraits,
                  $methodToken[1],
                  $localMethods
               );
            }
            if ($targets === []) {
               continue;
            }

            $this->dispatch(
               $tokens,
               $open,
               $close,
               $Context,
               $targets,
               $methodToken[1],
               $currentClass,
               $currentParent,
               $localParents,
               $localMethods,
               $localTraits,
               $localAliases,
               $localExcluded,
               $Issues
            );
         }
      }

      // :
      return new Result(file: $file, source: $source, issues: $Issues);
   }

   /**
    * Sound pre-filter: a file cannot statically invoke, extend or mix in any
    * indexed target class/trait unless at least one indexed target short name
    * appears case-insensitively in its source text.
    */
   private function match (string $source): bool
   {
      foreach ($this->Index->list() as $short) {
         if ($short !== '' && stripos($source, $short) !== false) {
            return true;
         }
      }

      // ? Parenthesized double-quoted class-name strings with hex/unicode/octal
      //   escapes can obscure short class names from raw-text matching (SC-5/R2-2/R2-3/R3-1).
      if (str_contains($source, '(')
         && str_contains($source, '"')
         && str_contains($source, '\\')
         && preg_match('/\((?:\s|\/\*[^*]*+(?:\*+(?!\/)[^*]*+)*+\*\/|\/\/[^\r\n]*[\r\n]|#[^\r\n]*[\r\n]|\()*+"[^"\\\\]*+(?:\\\\(?![xX][0-9a-fA-F]|u\{[0-9a-fA-F]+\}|[0-7])[\s\S][^"\\\\]*+)*+\\\\(?:[xX][0-9a-fA-F]|u\{[0-9a-fA-F]+\}|[0-7])/', $source) !== 0
      ) {
         return true;
      }

      return false;
   }

   /**
    * Check one call's argument list `[open+1 .. close-1]` against its marked parameters.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    * @param array<int,Entry> $Entries
    * @param array<int,Issue> $Issues
    */
   private function inspect (
      array $tokens,
      int $open,
      int $close,
      Context $Context,
      array $Entries,
      string $calledClass,
      string $method,
      null|string $currentClass,
      null|string $currentParent,
      array &$Issues
   ): void
   {
      $arguments = $this->split($tokens, $open + 1, $close);
      if ($arguments === []) {
         return;
      }

      // ? First-class callable syntax `Foo::bar(...)` is a closure reference, not a call
      if (count($arguments) === 1 && $this->defer($arguments[0])) {
         return;
      }

      /** @var array<string,Entry> $Named */
      $Named = [];
      /** @var array<int,Entry> $Indexed */
      $Indexed = [];
      foreach ($Entries as $Entry) {
         $Named[$Entry->name] = $Entry;
         $Indexed[$Entry->position] = $Entry;
      }

      /** @var array<string,true> $handled */
      $handled = [];
      $unpackedLine = null;
      $positional = 0;

      // @@
      foreach ($arguments as $slice) {
         $firstIndex = $this->seek($slice);
         if ($firstIndex === -1) {
            continue;
         }
         $firstToken = $slice[$firstIndex];
         $line = $this->locate($tokens, $open, $slice, $firstIndex);

         // ? Argument unpacking `...$args` — flagged below for any marked param not pinned
         if (is_array($firstToken) && $firstToken[0] === T_ELLIPSIS) {
            $unpackedLine ??= $line;
            continue;
         }

         // ! Named argument (`name: value`) vs positional argument
         $Entry = null;
         $valueTokens = $slice;
         $named = $this->label($slice, $firstIndex);
         if ($named !== null) {
            [$argName, $colonIndex] = $named;
            $Entry = $Named[$argName] ?? null;
            $valueTokens = array_slice($slice, $colonIndex + 1);
         }
         else {
            $Entry = $Indexed[$positional] ?? null;
            $positional++;
         }

         if ($Entry === null) {
            continue;
         }

         $handled[$Entry->name] = true;

         // ? Exact static secure default — safe
         $normalized = Expression::normalize($valueTokens, $Context, $open, $currentClass, $currentParent);
         if ($Entry->default !== null && $normalized !== null && $normalized === $Entry->default) {
            continue;
         }

         $callee = $this->describe($calledClass, $Entry, $method);
         $detail = $Entry->description !== '' ? " — {$Entry->description}" : '';
         $Issues[] = new Issue(
            type: 'relaxed_default',
            symbol: $Entry->name,
            kind: 'parameter',
            line: $line,
            message: "Relaxed security default: {$callee}(\${$Entry->name}){$detail} → "
               . 'remove the argument, pass the secure default, or record a Rules::Relaxations Exemption in bootgly.Lint.php'
         );
      }

      // @ Unpacked arguments may supply any marked parameter not already pinned explicitly
      if ($unpackedLine !== null) {
         foreach ($Entries as $Entry) {
            if (isset($handled[$Entry->name])) {
               continue;
            }
            $callee = $this->describe($calledClass, $Entry, $method);
            $detail = $Entry->description !== '' ? " — {$Entry->description}" : '';
            $Issues[] = new Issue(
               type: 'unpacked_relaxation',
               symbol: $Entry->name,
               kind: 'parameter',
               line: $unpackedLine,
               message: "Unpacked arguments may relax security default: {$callee}(\${$Entry->name}){$detail} → "
                  . 'pass the secure default explicitly or record a Rules::Relaxations Exemption in bootgly.Lint.php'
            );
         }
      }
   }

   /**
    * Map class inheritance edges, trait `use` edges, trait `as` aliases,
    * `insteadof` exclusions and direct method declarations present in the
    * current file (including anonymous classes keyed as `__anon_<brace>`) so
    * `self::`, `static::` and same-file subclasses/trait consumers resolve
    * even when `analyze()` runs standalone.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    *
    * @return array{
    *    array<string,string>,
    *    array<string,array<string,true>>,
    *    array<string,array<int,string>>,
    *    array<string,array<string,array{array<int,string>,string}>>,
    *    array<string,array<string,array<string,true>>>
    * }
    */
   private function map (array $tokens, int $count, Context $Context): array
   {
      /** @var array<string,string> $parents */
      $parents = [];
      /** @var array<string,array<string,true>> $methods */
      $methods = [];
      /** @var array<string,array<int,string>> $traits */
      $traits = [];
      /** @var array<string,array<string,array{array<int,string>,string}>> $aliases */
      $aliases = [];
      /** @var array<string,array<string,array<string,true>>> $excluded */
      $excluded = [];
      /** @var array<int,string> $pending */
      $pending = [];
      /** @var array<int,null|string> $frames */
      $frames = [];
      /** @var array<int,array{fqcn:string,depth:int}> $classes */
      $classes = [];

      for ($i = 0; $i < $count; $i++) {
         $token = $tokens[$i];
         if (is_array($token) === false) {
            if ($token === '{') {
               $fqcn = $pending[$i] ?? null;
               unset($pending[$i]);
               $frames[] = $fqcn;
               if ($fqcn !== null) {
                  $classes[] = ['fqcn' => $fqcn, 'depth' => count($frames)];
               }
            }
            else if ($token === '}') {
               $closed = array_pop($frames);
               if ($closed !== null) {
                  array_pop($classes);
               }
            }
            continue;
         }

         if ($token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
            $frames[] = null;
            continue;
         }

         if ($token[0] === T_CLASS || $token[0] === T_INTERFACE || $token[0] === T_TRAIT || $token[0] === T_ENUM) {
            if ($this->guard($tokens, $i, $count) === false) {
               continue;
            }
            $next = $this->advance($tokens, $i, $count);
            $named = $tokens[$next] ?? null;
            $fqcn = null;
            $scanFrom = $i;
            if (is_array($named) && $named[0] === T_STRING) {
               $fqcn = $Context->qualify($named[1], $i);
               $scanFrom = $next;
            }
            $parent = $this->inherit($tokens, $scanFrom, $count, $Context);
            $brace = $this->open($tokens, $scanFrom, $count);
            if ($brace !== -1) {
               $owner = $fqcn ?? "__anon_{$brace}";
               $pending[$brace] = $owner;
               if ($parent !== null) {
                  $parents[strtolower($owner)] = strtolower($parent);
               }
            }
            continue;
         }

         if ($token[0] === T_USE && $classes !== []) {
            $owner = $classes[count($classes) - 1];
            if (count($frames) === $owner['depth'] && Index::accept($tokens, $i, $count)) {
               $i = Index::mix(
                  $tokens,
                  $i,
                  $count,
                  $Context,
                  strtolower($owner['fqcn']),
                  $traits,
                  $aliases,
                  $excluded
               );
               continue;
            }
         }

         if ($token[0] === T_FUNCTION && $classes !== []) {
            $owner = $classes[count($classes) - 1];
            if (count($frames) !== $owner['depth']) {
               continue;
            }
            $nameIndex = $this->advance($tokens, $i, $count);
            if ($nameIndex !== -1 && $this->reference($tokens[$nameIndex] ?? null)) {
               $nameIndex = $this->advance($tokens, $nameIndex, $count);
            }
            $nameToken = $tokens[$nameIndex] ?? null;
            if ($nameIndex === -1 || is_array($nameToken) === false || $nameToken[0] === T_VARIABLE) {
               continue;
            }
            $methods[strtolower($owner['fqcn'])][strtolower($nameToken[1])] = true;
         }
      }

      return [$parents, $methods, $traits, $aliases, $excluded];
   }

   /**
    * Format the callee label for an issue message.
    */
   private function describe (string $calledClass, Entry $Entry, string $method): string
   {
      $declaringShort = $this->shorten($Entry->class);

      if (str_starts_with($calledClass, '__anon_')) {
         return "anonymous class ({$declaringShort}::{$Entry->method})";
      }

      $calledShort = $this->shorten($calledClass);
      if (strcasecmp($calledClass, $Entry->class) !== 0) {
         return "{$calledShort}::{$method} (inherited from {$declaringShort}::{$Entry->method})";
      }

      return "{$declaringShort}::{$Entry->method}";
   }

   /**
    * Short name of a canonical FQCN.
    */
   private function shorten (string $class): string
   {
      $slash = strrpos($class, '\\');

      return $slash === false ? $class : substr($class, $slash + 1);
   }

   /**
    * Split call arguments `[start .. end-1]` on top-level commas.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    *
    * @return array<int,array<int,array{int,string,int}|string>>
    */
   private function split (array $tokens, int $start, int $end): array
   {
      $arguments = [];
      $current = [];
      $depth = 0;

      for ($i = $start; $i < $end; $i++) {
         $token = $tokens[$i];
         if ($token === '(' || $token === '[' || $token === '{'
            || (is_array($token) && ($token[0] === T_ATTRIBUTE || $token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES))
         ) {
            $depth++;
            $current[] = $token;
            continue;
         }
         if ($token === ')' || $token === ']' || $token === '}') {
            $depth--;
            $current[] = $token;
            continue;
         }
         if ($token === ',' && $depth === 0) {
            if ($this->seek($current) !== -1) {
               $arguments[] = $current;
            }
            $current = [];
            continue;
         }
         $current[] = $token;
      }

      if ($this->seek($current) !== -1) {
         $arguments[] = $current;
      }

      return $arguments;
   }

   /**
    * Tell whether an argument slice is PHP's first-class callable marker `(...)`.
    *
    * @param array<int,array{int,string,int}|string> $slice
    */
   private function defer (array $slice): bool
   {
      $significant = [];
      foreach ($slice as $token) {
         if ($this->ignore($token) === false) {
            $significant[] = $token;
         }
      }

      return count($significant) === 1
         && is_array($significant[0])
         && $significant[0][0] === T_ELLIPSIS;
   }

   /**
    * Extract `[name, colonIndex]` when an argument slice opens with a named argument label.
    *
    * @param array<int,array{int,string,int}|string> $slice
    *
    * @return null|array{string,int}
    */
   private function label (array $slice, int $firstIndex): null|array
   {
      $first = $slice[$firstIndex];
      if (is_array($first) === false
         || $first[0] === T_VARIABLE
         || $first[0] === T_CONSTANT_ENCAPSED_STRING
         || $first[0] === T_LNUMBER
         || $first[0] === T_DNUMBER
      ) {
         return null;
      }

      $length = count($slice);
      for ($i = $firstIndex + 1; $i < $length; $i++) {
         if ($this->ignore($slice[$i])) {
            continue;
         }
         if ($slice[$i] === ':') {
            return [$first[1], $i];
         }

         return null;
      }

      return null;
   }

   /**
    * Resolve a class reference token (including `self`, `static`, `parent`).
    *
    * @param array{int,string,int}|string $token
    */
   private function resolve (
      array|string $token,
      Context $Context,
      int $index,
      null|string $currentClass,
      null|string $currentParent
   ): null|string
   {
      if (is_array($token) === false) {
         return null;
      }
      if ($token[0] === T_STATIC) {
         return $currentClass;
      }
      if ($token[0] === T_STRING) {
         $lower = strtolower($token[1]);
         if ($lower === 'self') {
            return $currentClass;
         }
         if ($lower === 'parent') {
            return $currentParent;
         }
      }
      if ($token[0] === T_STRING || $token[0] === T_NAME_QUALIFIED
         || $token[0] === T_NAME_FULLY_QUALIFIED || $token[0] === T_NAME_RELATIVE
      ) {
         return $Context->resolve($token[1], $token[0], $index);
      }

      return null;
   }

   /**
    * Resolve one class-name token into zero, one or (inside a trait body for
    * `self`/`static`/`parent`) multiple candidate target classes.
    *
    * @param array{int,string,int}|string $token
    * @param array<string,string> $localParents
    * @param array<string,array<int,string>> $localTraits
    * @param array<string,array<string,true>> $localMethods
    *
    * @return array<int,string>
    */
   private function target (
      array|string $token,
      Context $Context,
      int $index,
      null|string $currentClass,
      null|string $currentParent,
      bool $inTrait,
      array $localParents,
      array $localTraits,
      string $method = '',
      array $localMethods = []
   ): array
   {
      if (is_array($token) === false) {
         return [];
      }
      if ($inTrait && $currentClass !== null) {
         if ($token[0] === T_STATIC || ($token[0] === T_STRING && strcasecmp($token[1], 'self') === 0)) {
            return $this->Index->consume(
               $currentClass,
               parent: false,
               localParents: $localParents,
               localTraits: $localTraits,
               method: $method,
               localMethods: $localMethods
            );
         }
         if ($token[0] === T_STRING && strcasecmp($token[1], 'parent') === 0) {
            return $this->Index->consume($currentClass, parent: true, localParents: $localParents, localTraits: $localTraits);
         }
      }

      $resolved = $this->resolve($token, $Context, $index, $currentClass, $currentParent);

      return $resolved !== null ? [$resolved] : [];
   }

   /**
    * Resolve a parenthesized static class expression (`(Upgrade::class)`,
    * `(self::class)`, `(parent::class)`, `('Fully\\Qualified\\Name')`) into
    * candidate target classes (D33-STOR-M2).
    *
    * @param array<int,array{int,string,int}|string> $tokens
    * @param array<string,string> $localParents
    * @param array<string,array<int,string>> $localTraits
    * @param array<string,array<string,true>> $localMethods
    *
    * @return array<int,string>
    */
   private function unwrap (
      array $tokens,
      int $open,
      int $close,
      Context $Context,
      null|string $currentClass,
      null|string $currentParent,
      bool $inTrait,
      array $localParents,
      array $localTraits,
      string $method = '',
      array $localMethods = []
   ): array
   {
      /** @var array<int,array{int,array{int,string,int}|string}> $items */
      $items = [];
      for ($j = $open + 1; $j < $close; $j++) {
         $piece = $tokens[$j];
         if (is_array($piece)
            && ($piece[0] === T_WHITESPACE || $piece[0] === T_COMMENT || $piece[0] === T_DOC_COMMENT)
         ) {
            continue;
         }
         $items[] = [$j, $piece];
      }

      // @ Peel redundant outer parens `((Upgrade::class))`
      while (count($items) >= 2 && $items[0][1] === '(' && $items[count($items) - 1][1] === ')') {
         $depth = 0;
         $wrapsAll = true;
         $last = count($items) - 1;
         for ($k = 0; $k < $last; $k++) {
            if ($items[$k][1] === '(') {
               $depth++;
            }
            else if ($items[$k][1] === ')') {
               $depth--;
               if ($depth === 0) {
                  $wrapsAll = false;
                  break;
               }
            }
         }
         if ($wrapsAll === false) {
            break;
         }
         $items = array_slice($items, 1, -1);
      }

      $len = count($items);

      // # Constant class-name string `('Bootgly\WPI\...\Upgrade')`
      if ($len === 1 && is_array($items[0][1]) && $items[0][1][0] === T_CONSTANT_ENCAPSED_STRING) {
         $decoded = Expression::decode($items[0][1][1]);
         if ($decoded === null) {
            return [];
         }
         $fqcn = ltrim($decoded, '\\');
         if (preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*$/', $fqcn) === 1) {
            return [$fqcn];
         }

         return [];
      }

      // # `Class::class`, `self::class`, `static::class`, `parent::class`
      if ($len === 3
         && is_array($items[0][1])
         && is_array($items[1][1]) && $items[1][1][0] === T_PAAMAYIM_NEKUDOTAYIM
         && is_array($items[2][1]) && strcasecmp($items[2][1][1], 'class') === 0
      ) {
         return $this->target(
            $items[0][1],
            $Context,
            $items[0][0],
            $currentClass,
            $currentParent,
            $inTrait,
            $localParents,
            $localTraits,
            $method,
            $localMethods
         );
      }

      return [];
   }

   /**
    * Inspect a call site across one or more resolved target classes,
    * deduplicating inherited entries so trait calls are reported once.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    * @param array<int,string> $targets
    * @param array<string,string> $localParents
    * @param array<string,array<string,true>> $localMethods
    * @param array<string,array<int,string>> $localTraits
    * @param array<string,array<string,array{array<int,string>,string}>> $localAliases
    * @param array<string,array<string,array<string,true>>> $localExcluded
    * @param array<int,Issue> $Issues
    */
   private function dispatch (
      array $tokens,
      int $open,
      int $close,
      Context $Context,
      array $targets,
      string $method,
      null|string $currentClass,
      null|string $currentParent,
      array $localParents,
      array $localMethods,
      array $localTraits,
      array $localAliases,
      array $localExcluded,
      array &$Issues
   ): void
   {
      /** @var array<string,array{label:string,entries:array<string,Entry>}> $groups */
      $groups = [];
      foreach ($targets as $targetClass) {
         $Entries = $this->Index->find(
            $targetClass,
            $method,
            $localParents,
            $localMethods,
            $localTraits,
            $localAliases,
            $localExcluded
         );
         if ($Entries === []) {
            continue;
         }
         $ownerKey = strtolower($Entries[0]->class) . '::' . strtolower($Entries[0]->method);
         if (isset($groups[$ownerKey]) === false) {
            $groups[$ownerKey] = [
               'label'   => count($targets) === 1 ? $targetClass : $Entries[0]->class,
               'entries' => [],
            ];
         }
         foreach ($Entries as $Entry) {
            $groups[$ownerKey]['entries'][$Entry->name] = $Entry;
         }
      }

      foreach ($groups as $group) {
         $this->inspect(
            $tokens,
            $open,
            $close,
            $Context,
            array_values($group['entries']),
            $group['label'],
            $method,
            $currentClass,
            $currentParent,
            $Issues
         );
      }
   }

   /**
    * Find the matching `(` for a `)` at `$close`, or -1.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private function unwind (array $tokens, int $close): int
   {
      $depth = 0;
      for ($j = $close; $j >= 0; $j--) {
         $piece = $tokens[$j];
         if ($piece === ')') {
            $depth++;
         }
         else if ($piece === '(') {
            $depth--;
            if ($depth === 0) {
               return $j;
            }
         }
      }

      return -1;
   }

   /**
    * Find the matching `{` for a `}` at `$close`, or -1.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private function retract (array $tokens, int $close): int
   {
      $depth = 0;
      for ($j = $close; $j >= 0; $j--) {
         $piece = $tokens[$j];
         if ($piece === '}') {
            $depth++;
         }
         else if ($piece === '{'
            || (is_array($piece) && ($piece[0] === T_CURLY_OPEN || $piece[0] === T_DOLLAR_OPEN_CURLY_BRACES))
         ) {
            $depth--;
            if ($depth === 0) {
               return $j;
            }
         }
      }

      return -1;
   }

   /**
    * Read an optional `extends Parent` clause before the class body's `{`.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private function inherit (array $tokens, int $from, int $count, Context $Context): null|string
   {
      $parenDepth = 0;
      $bracketDepth = 0;

      for ($i = $from + 1; $i < $count; $i++) {
         $token = $tokens[$i];
         if ($token === '(') {
            $parenDepth++;
            continue;
         }
         if ($token === ')') {
            $parenDepth--;
            continue;
         }
         if ($token === '[' || (is_array($token) && $token[0] === T_ATTRIBUTE)) {
            $bracketDepth++;
            continue;
         }
         if ($token === ']') {
            $bracketDepth--;
            continue;
         }
         if ($parenDepth > 0 || $bracketDepth > 0) {
            continue;
         }
         if ($token === '{' || $token === ';') {
            return null;
         }
         if (is_array($token) && $token[0] === T_EXTENDS) {
            $next = $this->advance($tokens, $i, $count);
            $parent = $tokens[$next] ?? null;
            if (is_array($parent)
               && ($parent[0] === T_STRING || $parent[0] === T_NAME_QUALIFIED
                  || $parent[0] === T_NAME_FULLY_QUALIFIED || $parent[0] === T_NAME_RELATIVE)
            ) {
               return $Context->resolve($parent[1], $parent[0], $next);
            }

            return null;
         }
      }

      return null;
   }

   /**
    * Find the matching `)` for a `(` at `$open`, or -1.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private function pair (array $tokens, int $open, int $count): int
   {
      $depth = 0;
      for ($i = $open; $i < $count; $i++) {
         $token = $tokens[$i];
         if ($token === '(') {
            $depth++;
         }
         else if ($token === ')') {
            $depth--;
            if ($depth === 0) {
               return $i;
            }
         }
      }

      return -1;
   }

   /**
    * Find the closing `]` of an attribute group starting at `T_ATTRIBUTE`.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private function close (array $tokens, int $start, int $count): int
   {
      $depth = 1;
      for ($i = $start + 1; $i < $count; $i++) {
         $token = $tokens[$i];
         if ($token === '[' || (is_array($token) && $token[0] === T_ATTRIBUTE)) {
            $depth++;
         }
         else if ($token === ']') {
            $depth--;
            if ($depth === 0) {
               return $i;
            }
         }
      }

      return $count - 1;
   }

   /**
    * Locate the opening `{` of a class-like declaration starting after `$from`,
    * skipping any `(...)`, `[...]` or `#[...]` in anonymous class constructor arguments.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private function open (array $tokens, int $from, int $count): int
   {
      $parens = 0;
      $brackets = 0;

      for ($i = $from + 1; $i < $count; $i++) {
         $token = $tokens[$i];
         if ($token === '(') {
            $parens++;
         }
         else if ($token === ')') {
            $parens--;
         }
         else if ($token === '[' || (is_array($token) && $token[0] === T_ATTRIBUTE)) {
            $brackets++;
         }
         else if ($token === ']') {
            $brackets--;
         }
         else if ($parens === 0 && $brackets === 0) {
            if ($token === '{') {
               return $i;
            }
            if ($token === ';') {
               return -1;
            }
         }
      }

      return -1;
   }

   /**
    * Find the first significant token index in an argument slice, or -1.
    *
    * @param array<int,array{int,string,int}|string> $slice
    */
   private function seek (array $slice): int
   {
      foreach ($slice as $index => $token) {
         if ($this->ignore($token) === false) {
            return $index;
         }
      }

      return -1;
   }

   /**
    * Resolve the 1-based line number of an argument slice.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    * @param array<int,array{int,string,int}|string> $slice
    */
   private function locate (array $tokens, int $open, array $slice, int $firstIndex): int
   {
      $token = $slice[$firstIndex];
      if (is_array($token)) {
         return $token[2];
      }
      foreach ($slice as $piece) {
         if (is_array($piece)) {
            return $piece[2];
         }
      }
      for ($i = $open; $i >= 0; $i--) {
         if (is_array($tokens[$i])) {
            return $tokens[$i][2];
         }
      }

      return 1;
   }

   /**
    * Tell whether a keyword at `$i` is a genuine class-like declaration or
    * trait `use` statement (never a named argument, return-by-reference method
    * name, member access or typed class constant).
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private function guard (array $tokens, int $i, int $count): bool
   {
      $next = $this->advance($tokens, $i, $count);
      $nextToken = $tokens[$next] ?? null;
      if ($nextToken === ':') {
         return false;
      }

      $previous = $this->rewind($tokens, $i);
      if ($previous !== -1) {
         $prevToken = $tokens[$previous];
         if ($this->reference($prevToken)) {
            return false;
         }
         if (is_array($prevToken)
            && ($prevToken[0] === T_PAAMAYIM_NEKUDOTAYIM
               || $prevToken[0] === T_OBJECT_OPERATOR
               || $prevToken[0] === T_NULLSAFE_OBJECT_OPERATOR
               || $prevToken[0] === T_FUNCTION
               || $prevToken[0] === T_CONST)
         ) {
            return false;
         }
      }

      $current = $tokens[$i];
      if (is_array($current)
         && ($current[0] === T_CLASS || $current[0] === T_INTERFACE || $current[0] === T_TRAIT || $current[0] === T_ENUM)
      ) {
         if (is_array($nextToken) && $nextToken[0] === T_STRING) {
            return true;
         }
         if ($current[0] === T_CLASS) {
            return $this->anonymize($tokens, $i);
         }

         return false;
      }

      return true;
   }

   /**
    * Tell whether a `T_CLASS` token at `$i` belongs to an anonymous class
    * expression (`new [#[Attr]|readonly]* class`).
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private function anonymize (array $tokens, int $i): bool
   {
      $cursor = $this->rewind($tokens, $i);

      while ($cursor !== -1) {
         $token = $tokens[$cursor];
         if (is_array($token) && $token[0] === T_NEW) {
            return true;
         }
         if (is_array($token) && $token[0] === T_READONLY) {
            $cursor = $this->rewind($tokens, $cursor);
            continue;
         }
         if ($token === ']') {
            $depth = 1;
            $matched = false;
            for ($j = $cursor - 1; $j >= 0; $j--) {
               $piece = $tokens[$j];
               if ($piece === ']') {
                  $depth++;
               }
               else if ($piece === '[') {
                  $depth--;
                  if ($depth === 0) {
                     return false;
                  }
               }
               else if (is_array($piece) && $piece[0] === T_ATTRIBUTE) {
                  $depth--;
                  if ($depth === 0) {
                     $cursor = $this->rewind($tokens, $j);
                     $matched = true;
                     break;
                  }
               }
            }
            if ($matched) {
               continue;
            }
         }

         return false;
      }

      return false;
   }

   /**
    * Tell whether a token represents a PHP ampersand `&` (including PHP 8.1+ tokens).
    *
    * @param null|array{int,string,int}|string $token
    */
   private function reference (null|array|string $token): bool
   {
      return $token === '&'
         || (is_array($token)
            && ($token[0] === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG
               || $token[0] === T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG));
   }

   /**
    * Whether a token is whitespace or a comment.
    *
    * @param array{int,string,int}|string $token
    */
   private function ignore (array|string $token): bool
   {
      return is_array($token)
         && ($token[0] === T_WHITESPACE || $token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT);
   }
}
