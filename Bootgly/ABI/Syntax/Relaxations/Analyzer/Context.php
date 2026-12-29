<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Syntax\Relaxations\Analyzer;


use const T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG;
use const T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG;
use const T_AS;
use const T_ATTRIBUTE;
use const T_CLASS;
use const T_COMMENT;
use const T_CONST;
use const T_CURLY_OPEN;
use const T_DOC_COMMENT;
use const T_DOLLAR_OPEN_CURLY_BRACES;
use const T_ENUM;
use const T_FUNCTION;
use const T_INTERFACE;
use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_NAME_RELATIVE;
use const T_NAMESPACE;
use const T_NEW;
use const T_NULLSAFE_OBJECT_OPERATOR;
use const T_OBJECT_OPERATOR;
use const T_OPEN_TAG;
use const T_PAAMAYIM_NEKUDOTAYIM;
use const T_READONLY;
use const T_STRING;
use const T_TRAIT;
use const T_USE;
use const T_WHITESPACE;
use function array_pop;
use function count;
use function explode;
use function is_array;
use function ltrim;
use function strrpos;
use function strtolower;
use function substr;


/**
 * Namespace and `use` import table of one tokenized PHP file, used to resolve
 * class and constant references in both the declaration and call-site passes.
 *
 * Handles files with no namespace declaration (route files, tests), single
 * namespaces, multiple/bracketed namespaces, aliased imports and group `use`
 * declarations while ignoring closure `use ($var)`, trait `use` inside
 * class-like bodies, static calls (`Foo::use(...)`) and named arguments
 * (`use:`, `class:`, `enum:`, `trait:`, `interface:`, `namespace:`).
 */
class Context
{
   // * Metadata
   /**
    * Per namespace block: token span, namespace name and class/const import maps.
    *
    * @var array<int,array{start:int,end:int,namespace:string,classes:array<string,string>,consts:array<string,string>}>
    */
   public private(set) array $scopes = [];


   /**
    * Build the namespace and import scopes from `token_get_all()` output.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   public function __construct (array $tokens)
   {
      $count = count($tokens);
      $scope = [
         'start'     => 0,
         'end'       => $count > 0 ? $count - 1 : 0,
         'namespace' => '',
         'classes'   => [],
         'consts'    => [],
      ];
      $scopes = [];
      $started = false;

      // ! Track class-like brace depth so trait `use` inside a body is skipped;
      //   each class-like declaration registers its exact opening `{` token index
      //   so closures inside anonymous class constructor arguments never steal it
      /** @var array<int,true> */
      $classBraces = [];
      /** @var array<int,bool> True when that brace frame opened a class-like body */
      $frames = [];
      $classDepth = 0;

      // @@
      for ($i = 0; $i < $count; $i++) {
         $token = $tokens[$i];

         if (is_array($token) === false) {
            if ($token === '{') {
               $isClass = isset($classBraces[$i]);
               unset($classBraces[$i]);
               $frames[] = $isClass;
               if ($isClass) {
                  $classDepth++;
               }
            }
            else if ($token === '}') {
               $wasClass = array_pop($frames);
               if ($wasClass === true && $classDepth > 0) {
                  $classDepth--;
               }
            }
            continue;
         }

         if ($token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
            $frames[] = false;
            continue;
         }

         // @ Class-like declaration (named or `new [#[Attr]|readonly]* class`)
         if ($token[0] === T_CLASS || $token[0] === T_INTERFACE || $token[0] === T_TRAIT || $token[0] === T_ENUM) {
            if ($this->guard($tokens, $i, $count)) {
               $brace = $this->open($tokens, $i, $count);
               if ($brace !== -1) {
                  $classBraces[$brace] = true;
               }
            }
            continue;
         }

         // @ Namespace declaration
         if ($token[0] === T_NAMESPACE && $classDepth === 0 && $this->guard($tokens, $i, $count)) {
            $next = $this->advance($tokens, $i, $count);
            $followed = $tokens[$next] ?? null;
            if ($followed === '{' || (is_array($followed) && ($followed[0] === T_STRING || $followed[0] === T_NAME_QUALIFIED))) {
               if ($started) {
                  $scope['end'] = $i - 1;
                  $scopes[] = $scope;
               }
               $started = true;
               $namespace = is_array($followed) ? ltrim($followed[1], '\\') : '';
               $scope = [
                  'start'     => $i,
                  'end'       => $count - 1,
                  'namespace' => $namespace,
                  'classes'   => [],
                  'consts'    => [],
               ];
               $i = $next;
            }
            continue;
         }

         // @ Top-level `use` import statement (statement boundary + valid import head)
         if ($token[0] === T_USE && $classDepth === 0 && $this->accept($tokens, $i, $count)) {
            $end = $this->extract($tokens, $i, $count, $scope['classes'], $scope['consts']);
            if ($end > $i) {
               $i = $end;
            }
         }
      }

      $scopes[] = $scope;
      $this->scopes = $scopes;
   }

   /**
    * Qualify a newly declared class-like short name in the namespace active at `$index`.
    *
    * @param string $shortName The declared class, interface, trait or enum short name
    * @param int $index Token index of the declaration
    *
    * @return string Canonical FQCN without a leading backslash
    */
   public function qualify (string $shortName, int $index): string
   {
      $scope = $this->locate($index);
      $namespace = $scope['namespace'];

      // :
      return $namespace !== '' ? "{$namespace}\\{$shortName}" : $shortName;
   }

   /**
    * Resolve a class name token at `$index` to its canonical FQCN (no leading `\`).
    *
    * @param string $name The raw token text
    * @param int $tokenType One of `T_STRING`, `T_NAME_QUALIFIED`, `T_NAME_FULLY_QUALIFIED`, `T_NAME_RELATIVE`
    * @param int $index Token index of the reference
    *
    * @return string Canonical FQCN without a leading backslash
    */
   public function resolve (string $name, int $tokenType, int $index): string
   {
      // ?: Fully qualified (`\Foo\Bar`)
      if ($tokenType === T_NAME_FULLY_QUALIFIED) {
         return ltrim($name, '\\');
      }

      $scope = $this->locate($index);
      $namespace = $scope['namespace'];

      // ?: Namespace-relative (`namespace\Foo`)
      if ($tokenType === T_NAME_RELATIVE) {
         $relative = ltrim(substr($name, 10), '\\');

         return $namespace !== '' ? "{$namespace}\\{$relative}" : $relative;
      }

      // ?: Qualified (`Sub\Foo`) — first segment may be an imported alias
      if ($tokenType === T_NAME_QUALIFIED) {
         [$head, $tail] = explode('\\', $name, 2);
         $key = strtolower($head);
         if (isset($scope['classes'][$key])) {
            return "{$scope['classes'][$key]}\\{$tail}";
         }

         return $namespace !== '' ? "{$namespace}\\{$name}" : $name;
      }

      // ?: Unqualified (`Foo`) — imported alias or current namespace
      $key = strtolower($name);
      if (isset($scope['classes'][$key])) {
         return $scope['classes'][$key];
      }

      // :
      return $namespace !== '' ? "{$namespace}\\{$name}" : $name;
   }

   /**
    * Resolve a constant name token at `$index` when statically known.
    *
    * @param string $name The raw token text
    * @param int $tokenType One of `T_STRING`, `T_NAME_QUALIFIED`, `T_NAME_FULLY_QUALIFIED`, `T_NAME_RELATIVE`
    * @param int $index Token index of the reference
    *
    * @return null|string Canonical constant FQN, or null when unqualified lookup could fall back to global at runtime
    */
   public function refer (string $name, int $tokenType, int $index): null|string
   {
      // ?: Fully qualified (`\FOO` or `\A\B`)
      if ($tokenType === T_NAME_FULLY_QUALIFIED) {
         return ltrim($name, '\\');
      }

      $scope = $this->locate($index);
      $namespace = $scope['namespace'];

      // ?: Namespace-relative (`namespace\FOO`)
      if ($tokenType === T_NAME_RELATIVE) {
         $relative = ltrim(substr($name, 10), '\\');

         return $namespace !== '' ? "{$namespace}\\{$relative}" : $relative;
      }

      // ?: Qualified (`Sub\FOO`)
      if ($tokenType === T_NAME_QUALIFIED) {
         [$head, $tail] = explode('\\', $name, 2);
         $key = strtolower($head);
         if (isset($scope['classes'][$key])) {
            return "{$scope['classes'][$key]}\\{$tail}";
         }

         return $namespace !== '' ? "{$namespace}\\{$name}" : $name;
      }

      // ?: Imported constant (`use const A\B;`)
      if (isset($scope['consts'][$name])) {
         return $scope['consts'][$name];
      }

      // ?: Global namespace — unqualified constant is unambiguously global
      if ($namespace === '') {
         return $name;
      }

      // : Unqualified inside a namespace may resolve to local or global at runtime
      return null;
   }

   /**
    * Find the namespace scope covering token `$index`.
    *
    * @return array{start:int,end:int,namespace:string,classes:array<string,string>,consts:array<string,string>}
    */
   private function locate (int $index): array
   {
      foreach ($this->scopes as $scope) {
         if ($index >= $scope['start'] && $index <= $scope['end']) {
            return $scope;
         }
      }

      return $this->scopes[count($this->scopes) - 1];
   }

   /**
    * Tell whether a `T_USE` token at `$i` (outside any class body) starts a
    * genuine namespace `use` import statement rather than a closure `use`, a
    * static call (`Foo::use(...)`), a method call or a named argument (`use:`).
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private function accept (array $tokens, int $i, int $count): bool
   {
      if ($this->guard($tokens, $i, $count) === false) {
         return false;
      }

      // ? Previous significant token must be a statement boundary
      $previous = $this->rewind($tokens, $i);
      if ($previous !== -1) {
         $prevToken = $tokens[$previous];
         $boundary = $prevToken === ';'
            || $prevToken === '{'
            || $prevToken === '}'
            || (is_array($prevToken) && $prevToken[0] === T_OPEN_TAG);
         if ($boundary === false) {
            return false;
         }
      }

      // ? Next significant token must open an import target (`function`, `const`, or name)
      $next = $this->advance($tokens, $i, $count);
      $nextToken = $tokens[$next] ?? null;
      if ($next === -1 || is_array($nextToken) === false) {
         return false;
      }

      if ($nextToken[0] === T_FUNCTION || $nextToken[0] === T_CONST) {
         return true;
      }

      if ($nextToken[0] !== T_STRING
         && $nextToken[0] !== T_NAME_QUALIFIED
         && $nextToken[0] !== T_NAME_FULLY_QUALIFIED
      ) {
         return false;
      }

      // ? Reject `use foo:` or `use foo(`
      $after = $this->advance($tokens, $next, $count);
      $afterToken = $tokens[$after] ?? null;

      return $afterToken !== ':' && $afterToken !== '(';
   }

   /**
    * Parse a `use` statement starting at `$start` into `$classes` and `$consts`.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    * @param array<string,string> $classes
    * @param array<string,string> $consts
    *
    * @return int Index of the terminating `;`
    */
   private function extract (array $tokens, int $start, int $count, array &$classes, array &$consts): int
   {
      $cursor = $this->advance($tokens, $start, $count);
      if ($cursor === -1) {
         return $start;
      }

      // ! Leading `use function` / `use const` kind for the whole statement
      $baseKind = 'class';
      $first = $tokens[$cursor];
      if (is_array($first) && $first[0] === T_FUNCTION) {
         $baseKind = 'function';
         $cursor = $this->advance($tokens, $cursor, $count);
      }
      else if (is_array($first) && $first[0] === T_CONST) {
         $baseKind = 'const';
         $cursor = $this->advance($tokens, $cursor, $count);
      }
      if ($cursor === -1) {
         return $start;
      }

      // ! Collect tokens up to `;`
      $prefix = '';
      $inGroup = false;
      $kind = $baseKind;
      $name = '';
      $alias = '';
      $readingAlias = false;

      // @@
      for ($i = $cursor; $i < $count; $i++) {
         $token = $tokens[$i];

         if (is_array($token) && ($token[0] === T_WHITESPACE || $token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
            continue;
         }

         if ($token === '{') {
            $prefix = ltrim($name, '\\');
            $name = '';
            $alias = '';
            $readingAlias = false;
            $inGroup = true;
            $kind = $baseKind;
            continue;
         }

         if ($token === '}' || $token === ',' || $token === ';') {
            if ($name !== '') {
               $trimmed = ltrim($name, '\\');
               $full = $inGroup ? "{$prefix}{$trimmed}" : $trimmed;
               $full = ltrim($full, '\\');
               $short = $alias !== '' ? $alias : self::shorten($full);
               if ($kind === 'class') {
                  $classes[strtolower($short)] = $full;
               }
               else if ($kind === 'const') {
                  $consts[$short] = $full;
               }
            }
            $name = '';
            $alias = '';
            $readingAlias = false;
            $kind = $baseKind;
            if ($token === '}') {
               $inGroup = false;
               $prefix = '';
            }
            if ($token === ';') {
               return $i;
            }
            continue;
         }

         if (is_array($token) === false) {
            continue;
         }

         if ($inGroup && $name === '' && $token[0] === T_FUNCTION) {
            $kind = 'function';
            continue;
         }
         if ($inGroup && $name === '' && $token[0] === T_CONST) {
            $kind = 'const';
            continue;
         }
         if ($token[0] === T_AS) {
            $readingAlias = true;
            continue;
         }

         if ($readingAlias) {
            if ($token[0] === T_STRING) {
               $alias = $token[1];
            }
            continue;
         }

         if ($token[0] === T_STRING || $token[0] === T_NAME_QUALIFIED || $token[0] === T_NAME_FULLY_QUALIFIED) {
            $name .= $token[1];
         }
         else if ($token[1] === '\\') {
            $name .= '\\';
         }
      }

      // :
      return $count - 1;
   }

   /**
    * Short name of a qualified symbol.
    */
   private static function shorten (string $symbol): string
   {
      $slash = strrpos($symbol, '\\');

      return $slash === false ? $symbol : substr($symbol, $slash + 1);
   }

   /**
    * Tell whether a keyword at `$i` is a real declaration/statement opener
    * (never a named argument `class:`/`use:`, return-by-reference `function &class()`,
    * member access, typed class constant or stray keyword).
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private function guard (array $tokens, int $i, int $count): bool
   {
      // ? Named argument (`class:`, `enum:`, `trait:`, `interface:`, `use:`, `namespace:`)
      $next = $this->advance($tokens, $i, $count);
      $nextToken = $tokens[$next] ?? null;
      if ($nextToken === ':') {
         return false;
      }

      $previous = $this->rewind($tokens, $i);
      if ($previous !== -1) {
         $prevToken = $tokens[$previous];
         if ($prevToken === '&') {
            return false;
         }
         if (is_array($prevToken)
            && ($prevToken[0] === T_PAAMAYIM_NEKUDOTAYIM
               || $prevToken[0] === T_OBJECT_OPERATOR
               || $prevToken[0] === T_NULLSAFE_OBJECT_OPERATOR
               || $prevToken[0] === T_FUNCTION
               || $prevToken[0] === T_CONST
               || $prevToken[0] === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG
               || $prevToken[0] === T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG)
         ) {
            return false;
         }
      }

      $current = $tokens[$i];
      if (is_array($current)
         && ($current[0] === T_CLASS || $current[0] === T_INTERFACE || $current[0] === T_TRAIT || $current[0] === T_ENUM)
      ) {
         // ?: Named declaration (`class Foo`, `enum Bar`, `trait Baz`, `interface Qux`)
         if (is_array($nextToken) && $nextToken[0] === T_STRING) {
            return true;
         }
         // ?: Anonymous class (`new [#[Attr]|readonly]* class`)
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
    * Locate the opening `{` of a class-like declaration starting at `$start`,
    * skipping any `(...)`, `[...]` or `#[...]` in anonymous class constructor arguments.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private function open (array $tokens, int $start, int $count): int
   {
      $parens = 0;
      $brackets = 0;

      for ($i = $start + 1; $i < $count; $i++) {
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
    * Previous significant token index, or -1.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private function rewind (array $tokens, int $i): int
   {
      for ($j = $i - 1; $j >= 0; $j--) {
         $token = $tokens[$j];
         if (is_array($token) === false
            || ($token[0] !== T_WHITESPACE && $token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT)
         ) {
            return $j;
         }
      }

      return -1;
   }

   /**
    * Next significant token index, or -1.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private function advance (array $tokens, int $i, int $count): int
   {
      for ($j = $i + 1; $j < $count; $j++) {
         $token = $tokens[$j];
         if (is_array($token) === false
            || ($token[0] !== T_WHITESPACE && $token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT)
         ) {
            return $j;
         }
      }

      return -1;
   }
}
