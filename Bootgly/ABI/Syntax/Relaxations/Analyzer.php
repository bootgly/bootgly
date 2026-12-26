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
use const T_CLASS;
use const T_COMMENT;
use const T_CONST;
use const T_CONSTANT_ENCAPSED_STRING;
use const T_CURLY_OPEN;
use const T_DNUMBER;
use const T_DOC_COMMENT;
use const T_DOLLAR_OPEN_CURLY_BRACES;
use const T_ELLIPSIS;
use const T_ENUM;
use const T_EXTENDS;
use const T_FUNCTION;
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
use const T_TRAIT;
use const T_USE;
use const T_VARIABLE;
use const T_WHITESPACE;
use function array_pop;
use function array_slice;
use function count;
use function file_get_contents;
use function is_array;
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
      /** @var array<int,array{fqcn:string,parent:null|string}> $pending */
      $pending = [];
      /** @var array<int,null|array{fqcn:string,parent:null|string}> $frames */
      $frames = [];
      /** @var array<int,array{fqcn:string,parent:null|string}> $classes */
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
                  'fqcn'   => $fqcn ?? "__anon_{$brace}",
                  'parent' => $parent,
               ];
            }
            continue;
         }

         $current = $classes !== [] ? $classes[count($classes) - 1] : null;
         $currentClass = $current['fqcn'] ?? null;
         $currentParent = $current['parent'] ?? null;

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

            // # Named instantiation `new X(...)`
            $targetClass = $this->resolve($targetToken, $Context, $cursor, $currentClass, $currentParent);
            if ($targetClass === null) {
               continue;
            }
            $open = $this->advance($tokens, $cursor, $count);
            if ($open === -1 || ($tokens[$open] ?? null) !== '(') {
               continue;
            }
            $close = $this->pair($tokens, $open, $count);
            if ($close === -1) {
               continue;
            }

            $Entries = $this->Index->find(
               $targetClass,
               '__construct',
               $localParents,
               $localMethods,
               $localTraits,
               $localAliases,
               $localExcluded
            );
            if ($Entries !== []) {
               $this->inspect(
                  $tokens,
                  $open,
                  $close,
                  $Context,
                  $Entries,
                  $targetClass,
                  '__construct',
                  $currentClass,
                  $currentParent,
                  $Issues
               );
            }
            continue;
         }

         // @ Static method call `ClassName::method(...)`
         if ($token[0] === T_PAAMAYIM_NEKUDOTAYIM) {
            $left = $this->rewind($tokens, $i);
            $leftToken = $tokens[$left] ?? null;
            if ($left === -1 || $leftToken === null) {
               continue;
            }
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

            $targetClass = $this->resolve($leftToken, $Context, $left, $currentClass, $currentParent);
            if ($targetClass === null) {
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

            $methodName = $methodToken[1];
            $Entries = $this->Index->find(
               $targetClass,
               $methodName,
               $localParents,
               $localMethods,
               $localTraits,
               $localAliases,
               $localExcluded
            );
            if ($Entries !== []) {
               $this->inspect(
                  $tokens,
                  $open,
                  $close,
                  $Context,
                  $Entries,
                  $targetClass,
                  $methodName,
                  $currentClass,
                  $currentParent,
                  $Issues
               );
            }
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
