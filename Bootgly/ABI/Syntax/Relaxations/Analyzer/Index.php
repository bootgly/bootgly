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
use const T_CONSTANT_ENCAPSED_STRING;
use const T_CURLY_OPEN;
use const T_DOC_COMMENT;
use const T_DOLLAR_OPEN_CURLY_BRACES;
use const T_ENUM;
use const T_EXTENDS;
use const T_FINAL;
use const T_FUNCTION;
use const T_INSTEADOF;
use const T_INTERFACE;
use const T_MATCH;
use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_NAME_RELATIVE;
use const T_NEW;
use const T_NULLSAFE_OBJECT_OPERATOR;
use const T_OBJECT_OPERATOR;
use const T_PAAMAYIM_NEKUDOTAYIM;
use const T_PRIVATE;
use const T_PROTECTED;
use const T_PUBLIC;
use const T_READONLY;
use const T_STRING;
use const T_TRAIT;
use const T_USE;
use const T_VARIABLE;
use const T_WHITESPACE;
use function array_keys;
use function array_map;
use function array_merge;
use function array_pop;
use function array_values;
use function count;
use function file_get_contents;
use function implode;
use function is_array;
use function ltrim;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function realpath;
use function str_contains;
use function strcasecmp;
use function stripos;
use function strrpos;
use function strtolower;
use function substr;
use function token_get_all;

use Bootgly\ABI\Syntax\Relaxation;


/**
 * Pass 1 declaration index for `Rules::Relaxations`: scans PHP files read-only
 * for `#[Relaxation]` parameter attributes, class inheritance (`extends`) and
 * trait usage (`use Trait;`) edges so Pass 2 can resolve constructors, static
 * methods, subclasses and trait consumers without executing scanned files.
 *
 * Uses a two-stage fixpoint scan (`index()`): Stage 1a tokenizes only files
 * mentioning `Relaxation` to discover marked classes/traits; Stage 1b then
 * expands `extends` and trait `use` candidates only when they mention an
 * already-discovered target short name, repeating until fixpoint.
 */
class Index
{
   // * Metadata
   /**
    * Marked parameters indexed by `strtolower($class)`, `strtolower($method)`, then parameter name.
    *
    * @var array<string,array<string,array<string,Entry>>>
    */
   private array $Entries = [];
   /**
    * Direct parent map: `strtolower($child)` => `strtolower($parent)`.
    *
    * @var array<string,string>
    */
   private array $parents = [];
   /**
    * Class-body trait `use` edges: `strtolower($owner)` => `array<int,string>` (lowercased trait FQCNs).
    *
    * @var array<string,array<int,string>>
    */
   private array $traits = [];
   /**
    * Trait `as` method aliases: `strtolower($owner)` => `strtolower($alias)` => `[array<int,string> $targetTraits, string $origMethod]`.
    *
    * @var array<string,array<string,array{array<int,string>,string}>>
    */
   private array $aliases = [];
   /**
    * Trait `insteadof` conflict exclusions: `strtolower($owner)` => `strtolower($method)` => `array<string,true>` (excluded trait FQCNs).
    *
    * @var array<string,array<string,array<string,true>>>
    */
   private array $excluded = [];
   /**
    * Trait definitions already parsed into this index (`strtolower($traitFqcn)` => true).
    *
    * @var array<string,true>
    */
   private array $definedTraits = [];
   /**
    * Traits referenced inside anonymous classes (`strtolower($traitFqcn)` => true),
    * consulted by Stage 1c without polluting `$traits` or `$targets` (R3S-03).
    *
    * @var array<string,true>
    */
   private array $referencedTraits = [];
   /**
    * Direct parent classes of anonymous classes using each trait:
    * `strtolower($traitFqcn)` => `array<strtolower($parentFqcn),true>`.
    *
    * @var array<string,array<string,true>>
    */
   private array $anonymousParents = [];
   /**
    * Reverse map of traits transitively mixed into reachable marked classes/subclasses:
    * `strtolower($traitFqcn)` => `array<strtolower($consumerFqcn),true>`.
    *
    * @var array<string,array<string,true>>
    */
   private array $consumers = [];
   /**
    * Reverse map of reachable parent classes of anonymous subclasses using each trait:
    * `strtolower($traitFqcn)` => `array<strtolower($parentFqcn),true>`.
    *
    * @var array<string,array<string,true>>
    */
   private array $anonymousConsumers = [];
   /**
    * Methods declared directly on each class/trait: `strtolower($owner)` => `array<string,true>`.
    *
    * @var array<string,array<string,true>>
    */
   private array $methods = [];
   /**
    * Canonical file paths already tokenized/scanned into this index (prevents duplicate work/entries).
    *
    * @var array<string,true>
    */
   private array $scanned = [];
   /**
    * Unscanned candidate files containing `extends` persisted across incremental `index()` calls (paths only).
    *
    * @var array<string,string>
    */
   private array $candidates = [];
   /**
    * File batches passed to `index()` persisted across incremental calls (consulted only when marked traits
    * or cross-file unmarked override traits need resolution; zero per-file overhead in Stage 1a).
    *
    * @var array<int,array<int,string>>
    */
   private array $batches = [];
   /**
    * Marked traits discovered so far (`strtolower($traitFqcn)` => true).
    *
    * @var array<string,true>
    */
   private array $markedTraits = [];
   /**
    * Lowercased short names of every marked class/trait and every transitive
    * subclass or trait consumer discovered so far (used as a sound Pass 2 pre-filter).
    *
    * @var array<string,true>
    */
   private array $targets = [];
   /** Total number of distinct `#[Relaxation]` parameters indexed across all scanned files */
   public private(set) int $count = 0;


   /**
    * Two-stage fixpoint Pass 1 scan over a batch of PHP files (order-independent
    * across incremental `index()` calls).
    *
    * @param array<int,string> $files Absolute paths to PHP files
    *
    * @return int Total number of distinct `#[Relaxation]` parameters indexed
    */
   public function index (array $files): int
   {
      if ($files !== []) {
         $this->batches[] = $files;
      }

      // @ Stage 1a: tokenize ONLY files mentioning `#[` and `relaxation`;
      //   persist `extends` candidate paths without retaining file bodies in RAM
      foreach ($files as $file) {
         $key = realpath($file) ?: $file;
         if (isset($this->scanned[$key])) {
            continue;
         }

         $source = @file_get_contents($file);
         if ($source === false || $source === '') {
            $this->scanned[$key] = true;
            unset($this->candidates[$key]);
            continue;
         }

         if (str_contains($source, '#[') && stripos($source, 'relaxation') !== false) {
            $this->scanned[$key] = true;
            unset($this->candidates[$key]);
            $this->parse($file, $source);
            continue;
         }
         if (preg_match('/extends/i', $source) === 1) {
            $this->candidates[$key] = $file;
         }
      }

      if ($this->count === 0) {
         return 0;
      }

      // @ Stage 1b: fixpoint expansion of subclasses (`extends`) and trait consumers (`use`);
      //   expand Stage 1a same-file subclasses/consumers before seeding the first frontier
      $this->expand();
      $withTraits = $this->markedTraits !== [];
      /** @var array<string,string> $pool canonical => pathname */
      $pool = $this->candidates;
      if ($withTraits) {
         foreach ($this->batches as $batch) {
            foreach ($batch as $file) {
               $key = realpath($file) ?: $file;
               if (isset($this->scanned[$key]) || isset($pool[$key])) {
                  continue;
               }
               $pool[$key] = $file;
            }
         }
      }

      /** @var array<int,string> $frontier */
      $frontier = array_keys($this->targets);

      while ($frontier !== [] && $pool !== []) {
         $before = $this->targets;

         $alt = implode('|', array_map(
            static fn (string $name): string => preg_quote($name, '/'),
            $frontier
         ));
         $idBoundary = '(?<![A-Za-z0-9_\x80-\xff])';
         $idEnd = '(?![A-Za-z0-9_\x80-\xff])';
         $wordPattern = "/{$idBoundary}(?:{$alt}){$idEnd}/i";
         $extendsPattern = "/\\bextends(?:\\s++|\\/\\*[\\s\\S]*?\\*\\/|\\/\\/[^\\n]*+|#(?!\\[)[^\\n]*+)++\\\\?(?:[A-Za-z_\\x80-\\xff][A-Za-z0-9_\\x80-\\xff]*+\\\\)*+{$idBoundary}(?:{$alt}){$idEnd}/i";
         $useStatementPattern = '/\buse\b(?>[^;}\/#]*)(?:(?:\/\*[\s\S]*?\*\/|\/\/[^\n]*|#(?!\[)[^\n]*|\/(?![*\/])|#(?=\[))(?>[^;}\/#]*))*[;}]/i';

         foreach ($pool as $key => $file) {
            if (isset($this->scanned[$key])) {
               unset($pool[$key], $this->candidates[$key]);
               continue;
            }
            $source = @file_get_contents($file);
            if ($source === false || $source === '') {
               $this->scanned[$key] = true;
               unset($pool[$key], $this->candidates[$key]);
               continue;
            }

            if (preg_match($wordPattern, $source) !== 1) {
               continue;
            }

            $matched = preg_match($extendsPattern, $source) === 1;
            if ($matched === false && preg_match_all($useStatementPattern, $source, $statements) > 0) {
               foreach ($statements[0] as $statement) {
                  if (preg_match($wordPattern, $statement) === 1
                     && ($withTraits || preg_match('/\bas\b/i', $statement) === 1)
                  ) {
                     $matched = true;
                     break;
                  }
               }
            }

            if ($matched) {
               $this->scanned[$key] = true;
               unset($pool[$key], $this->candidates[$key]);
               $this->parse($file, $source);
            }
         }

         // ! Recompute transitive targets so newly attached subclasses/consumers enter the next frontier
         $this->expand();
         $frontier = [];
         foreach ($this->targets as $short => $flag) {
            if (isset($before[$short]) === false) {
               $frontier[] = $short;
            }
         }
      }

      // @ Stage 1c (R2S-08): when a reachable subclass uses cross-file unmarked
      //   override traits whose definitions were not yet scanned, parse those trait files
      $this->complete();
      $this->expand();

      // :
      return $this->count;
   }

   /**
    * Scan one PHP file directly into the index (single-file entry point).
    *
    * @param string $file Absolute path to the PHP file
    */
   public function scan (string $file): void
   {
      $key = realpath($file) ?: $file;
      if (isset($this->scanned[$key])) {
         return;
      }
      $this->scanned[$key] = true;

      $source = @file_get_contents($file);
      if ($source === false || $source === '') {
         return;
      }

      if (stripos($source, 'relaxation') === false
         && stripos($source, 'extends') === false
         && stripos($source, 'use') === false
      ) {
         return;
      }

      $this->parse($file, $source);
      $this->expand();
   }

   /**
    * Return the lowercased short names of every indexed marked class/trait and
    * every known transitive subclass or trait consumer.
    *
    * @return array<int,string>
    */
   public function list (): array
   {
      return array_keys($this->targets);
   }

   /**
    * Find the marked `#[Relaxation]` parameters of `$class::$method`, walking
    * used traits (including `as` aliases and `insteadof` conflict exclusions)
    * and parent classes when `$class` inherits `$method` without overriding it.
    *
    * @param string $class Canonical FQCN without a leading backslash
    * @param string $method Method name (case-insensitive)
    * @param array<string,string> $localParents Same-file `strtolower($child) => strtolower($parent)` fallback map
    * @param array<string,array<string,true>> $localMethods Same-file declared methods fallback map
    * @param array<string,array<int,string>> $localTraits Same-file trait `use` fallback map
    * @param array<string,array<string,array{array<int,string>,string}>> $localAliases Same-file trait `as` alias map
    * @param array<string,array<string,array<string,true>>> $localExcluded Same-file trait `insteadof` exclusion map
    *
    * @return array<int,Entry>
    */
   public function find (
      string $class,
      string $method,
      array $localParents = [],
      array $localMethods = [],
      array $localTraits = [],
      array $localAliases = [],
      array $localExcluded = []
   ): array
   {
      $current = strtolower($class);
      $methodKey = strtolower($method);
      /** @var array<string,true> $visited */
      $visited = [];

      // @@ Walk class inheritance chain with cycle guard
      while ($current !== '' && isset($visited[$current]) === false) {
         $visited[$current] = true;

         if (isset($this->Entries[$current][$methodKey])) {
            return array_values($this->Entries[$current][$methodKey]);
         }
         // ? Declared directly without #[Relaxation] — does not inherit trait or parent marks
         if (isset($this->methods[$current][$methodKey]) || isset($localMethods[$current][$methodKey])) {
            return [];
         }

         // @ Check traits mixed into `$current` (PHP precedence: direct method > trait > parent class)
         $traitResult = $this->search($current, $methodKey, $localMethods, $localTraits, $localAliases, $localExcluded);
         if ($traitResult !== null) {
            return $traitResult;
         }

         $current = $this->parents[$current] ?? $localParents[$current] ?? '';
      }

      // :
      return [];
   }

   /**
    * Resolve the consuming classes (for `self`/`static`) or their parents (for
    * `parent`) when analyzing a call inside `$trait`.
    *
    * @param string $trait Canonical trait FQCN without a leading backslash
    * @param bool $parent True for `parent::` / `new parent`, false for `self`/`static`
    * @param array<string,string> $localParents Same-file `strtolower($child) => strtolower($parent)` map
    * @param array<string,array<int,string>> $localTraits Same-file trait `use` map
    * @param string $method Invoked method name (for trait unmarked-override filtering on anonymous consumers)
    * @param array<string,array<string,true>> $localMethods Same-file declared methods map
    *
    * @return array<int,string> Canonical lowercased FQCNs to query against `find()`
    */
   public function consume (
      string $trait,
      bool $parent = false,
      array $localParents = [],
      array $localTraits = [],
      string $method = '',
      array $localMethods = []
   ): array
   {
      $traitKey = strtolower($trait);

      /** @var array<string,true> $consumers */
      $consumers = $this->consumers[$traitKey] ?? [];
      /** @var array<string,true> $anonParents */
      $anonParents = $this->anonymousConsumers[$traitKey] ?? [];

      // @ Merge same-file trait edges so single-file analysis without full `index()` also works
      if ($localTraits !== []) {
         /** @var array<string,array<int,string>> $reverse */
         $reverse = [];
         foreach ($this->traits as $owner => $used) {
            foreach ($used as $usedTrait) {
               $reverse[$usedTrait][] = $owner;
            }
         }
         foreach ($localTraits as $owner => $used) {
            foreach ($used as $usedTrait) {
               $reverse[$usedTrait][] = $owner;
            }
         }

         /** @var array<string,true> $visited */
         $visited = [$traitKey => true];
         $queue = [$traitKey];
         while ($queue !== []) {
            $current = array_pop($queue);
            foreach ($reverse[$current] ?? [] as $owner) {
               if (isset($visited[$owner])) {
                  continue;
               }
               $visited[$owner] = true;
               $queue[] = $owner;
               if (isset($this->definedTraits[$owner]) === false) {
                  $consumers[$owner] = true;
               }
            }
         }
      }

      if ($parent === false) {
         $targets = [$traitKey => true];
         foreach ($consumers as $consumer => $flag) {
            $targets[$consumer] = true;
         }
         // @ Include anonymous-subclass parent targets unless `$trait` itself
         //   declares an unmarked override of `$method` (SC-4).
         if ($anonParents !== []) {
            $methodKey = strtolower($method);
            $traitUnmarked = $methodKey !== ''
               && isset($this->Entries[$traitKey][$methodKey]) === false
               && (isset($this->methods[$traitKey][$methodKey]) || isset($localMethods[$traitKey][$methodKey]));
            if ($traitUnmarked === false) {
               foreach ($anonParents as $anonParent => $flag) {
                  $targets[$anonParent] = true;
               }
            }
         }

         return array_keys($targets);
      }

      /** @var array<string,true> $parents */
      $parents = $anonParents;
      foreach ($consumers as $consumer => $flag) {
         $resolvedParent = $this->parents[$consumer] ?? $localParents[$consumer] ?? null;
         if ($resolvedParent !== null && $resolvedParent !== '') {
            $parents[$resolvedParent] = true;
         }
      }

      // :
      return array_keys($parents);
   }

   /**
    * Clear all indexed declarations, inheritance/trait edges and scan cache.
    */
   public function reset (): void
   {
      $this->Entries = [];
      $this->parents = [];
      $this->traits = [];
      $this->aliases = [];
      $this->excluded = [];
      $this->definedTraits = [];
      $this->referencedTraits = [];
      $this->anonymousParents = [];
      $this->consumers = [];
      $this->anonymousConsumers = [];
      $this->methods = [];
      $this->scanned = [];
      $this->candidates = [];
      $this->batches = [];
      $this->markedTraits = [];
      $this->targets = [];
      $this->count = 0;
   }

   /**
    * Search traits used by `$owner` recursively for `$methodKey`, respecting
    * `as` aliases, `insteadof` conflict exclusions and direct trait overrides.
    *
    * @param array<string,array<string,true>> $localMethods
    * @param array<string,array<int,string>> $localTraits
    * @param array<string,array<string,array{array<int,string>,string}>> $localAliases
    * @param array<string,array<string,array<string,true>>> $localExcluded
    *
    * @return null|array<int,Entry> Entries if marked, `[]` if trait declares unmarked override, `null` if absent
    */
   private function search (
      string $owner,
      string $methodKey,
      array $localMethods,
      array $localTraits,
      array $localAliases,
      array $localExcluded
   ): null|array
   {
      /** @var array<int,array{string,string}> $queue list of [traitFqcn, methodKey] */
      $queue = [];

      // ! Seed from owner-level `as` alias first, then direct non-excluded traits
      $ownerAlias = $this->aliases[$owner][$methodKey] ?? $localAliases[$owner][$methodKey] ?? null;
      if ($ownerAlias !== null) {
         [$aliasTargets, $origMethod] = $ownerAlias;
         $candidates = $aliasTargets !== []
            ? $aliasTargets
            : array_merge($this->traits[$owner] ?? [], $localTraits[$owner] ?? []);
         foreach ($candidates as $target) {
            if ($target !== '') {
               $queue[] = [$target, $origMethod];
            }
         }
      }

      $ownerExcluded = ($this->excluded[$owner][$methodKey] ?? []) + ($localExcluded[$owner][$methodKey] ?? []);
      foreach (array_merge($this->traits[$owner] ?? [], $localTraits[$owner] ?? []) as $trait) {
         if ($trait !== '' && isset($ownerExcluded[$trait]) === false) {
            $queue[] = [$trait, $methodKey];
         }
      }

      if ($queue === []) {
         return null;
      }

      /** @var array<string,true> $visited */
      $visited = [];
      $cursor = 0;
      $overridden = false;

      while ($cursor < count($queue)) {
         [$trait, $curMethod] = $queue[$cursor++];
         $visitKey = "{$trait}\0{$curMethod}";
         if ($trait === '' || isset($visited[$visitKey])) {
            continue;
         }
         $visited[$visitKey] = true;

         if (isset($this->Entries[$trait][$curMethod])) {
            return array_values($this->Entries[$trait][$curMethod]);
         }
         // ? Direct unmarked override on `$trait` cuts off nested traits of `$trait` (R2S-05)
         if (isset($this->methods[$trait][$curMethod]) || isset($localMethods[$trait][$curMethod])) {
            $overridden = true;
            continue;
         }

         // @ Check trait-level `as` alias on `$trait`
         $traitAlias = $this->aliases[$trait][$curMethod] ?? $localAliases[$trait][$curMethod] ?? null;
         if ($traitAlias !== null) {
            [$aliasTargets, $origMethod] = $traitAlias;
            $candidates = $aliasTargets !== []
               ? $aliasTargets
               : array_merge($this->traits[$trait] ?? [], $localTraits[$trait] ?? []);
            foreach ($candidates as $target) {
               if ($target !== '' && isset($visited["{$target}\0{$origMethod}"]) === false) {
                  $queue[] = [$target, $origMethod];
               }
            }
         }

         // @ Traverse non-excluded nested traits of `$trait`
         $traitExcluded = ($this->excluded[$trait][$curMethod] ?? []) + ($localExcluded[$trait][$curMethod] ?? []);
         foreach (array_merge($this->traits[$trait] ?? [], $localTraits[$trait] ?? []) as $nested) {
            if ($nested !== '' && isset($traitExcluded[$nested]) === false
               && isset($visited["{$nested}\0{$curMethod}"]) === false
            ) {
               $queue[] = [$nested, $curMethod];
            }
         }
      }

      return $overridden ? [] : null;
   }

   /**
    * Parse any unscanned cross-file trait definitions referenced by reachable
    * subclasses (R2S-08) so unmarked trait overrides suppress inherited parent marks.
    */
   private function complete (): void
   {
      if (($this->traits === [] && $this->referencedTraits === []) || $this->batches === []) {
         return;
      }

      /** @var array<string,true> $checked */
      $checked = [];

      while (true) {
         $missingShorts = [];
         foreach ($this->traits as $used) {
            foreach ($used as $trait) {
               if ($trait !== '' && isset($this->definedTraits[$trait]) === false && isset($checked[$trait]) === false) {
                  $checked[$trait] = true;
                  $short = self::shorten($trait);
                  if ($short !== '') {
                     $missingShorts[$short] = true;
                  }
               }
            }
         }
         foreach ($this->referencedTraits as $trait => $flag) {
            if ($trait !== '' && isset($this->definedTraits[$trait]) === false && isset($checked[$trait]) === false) {
               $checked[$trait] = true;
               $short = self::shorten($trait);
               if ($short !== '') {
                  $missingShorts[$short] = true;
               }
            }
         }

         if ($missingShorts === []) {
            return;
         }

         $alt = implode('|', array_map(
            static fn (string $name): string => preg_quote($name, '/'),
            array_keys($missingShorts)
         ));
         $idBoundary = '(?<![A-Za-z0-9_\x80-\xff])';
         $idEnd = '(?![A-Za-z0-9_\x80-\xff])';
         $traitPattern = "/\\btrait(?:\\s++|\\/\\*[\\s\\S]*?\\*\\/|\\/\\/[^\\n]*+|#(?!\\[)[^\\n]*+)++{$idBoundary}(?:{$alt}){$idEnd}/i";

         $foundAny = false;
         foreach ($this->batches as $batch) {
            foreach ($batch as $file) {
               $key = realpath($file) ?: $file;
               if (isset($this->scanned[$key])) {
                  continue;
               }
               $source = @file_get_contents($file);
               if ($source === false || $source === '') {
                  $this->scanned[$key] = true;
                  continue;
               }
               if (preg_match($traitPattern, $source) === 1) {
                  $this->scanned[$key] = true;
                  unset($this->candidates[$key]);
                  $this->parse($file, $source);
                  $foundAny = true;
               }
            }
         }

         if ($foundAny === false) {
            return;
         }
      }
   }

   /**
    * Expand `$this->targets` with the short names of all marked classes/traits
    * and any indexed subclasses or trait consumers that transitively reach one.
    */
   private function expand (): void
   {
      /** @var array<string,true> $reachable */
      $reachable = [];
      foreach ($this->Entries as $classKey => $methods) {
         $reachable[$classKey] = true;
         $this->targets[self::shorten($classKey)] = true;
      }

      $changed = true;
      while ($changed) {
         $changed = false;
         foreach ($this->parents as $child => $parent) {
            if (isset($reachable[$parent]) && isset($reachable[$child]) === false) {
               $reachable[$child] = true;
               $this->targets[self::shorten($child)] = true;
               $changed = true;
            }
         }
         foreach ($this->traits as $owner => $used) {
            if (isset($reachable[$owner])) {
               continue;
            }
            foreach ($used as $trait) {
               if (isset($reachable[$trait])) {
                  $reachable[$owner] = true;
                  $this->targets[self::shorten($owner)] = true;
                  $changed = true;
                  break;
               }
            }
         }
      }

      // @ Reverse trait-to-consumer edges for reachable marked classes/subclasses:
      //   enables Pass 2 to analyze `parent::__construct()` / `new self()` / `new static()`
      //   inside unmarked traits mixed into marked subclasses (D33-STOR-M1).
      $this->consumers = [];
      $this->anonymousConsumers = [];

      foreach ($reachable as $owner => $flag) {
         if (isset($this->definedTraits[$owner])) {
            continue;
         }
         $queue = $this->traits[$owner] ?? [];
         /** @var array<string,true> $seenTraits */
         $seenTraits = [];
         while ($queue !== []) {
            $trait = array_pop($queue);
            if ($trait === '' || isset($seenTraits[$trait])) {
               continue;
            }
            $seenTraits[$trait] = true;
            $this->consumers[$trait][$owner] = true;
            $this->targets[self::shorten($trait)] = true;
            foreach ($this->traits[$trait] ?? [] as $nested) {
               if ($nested !== '' && isset($seenTraits[$nested]) === false) {
                  $queue[] = $nested;
               }
            }
         }
      }

      foreach ($this->anonymousParents as $rootTrait => $parentSet) {
         $matchedParents = [];
         foreach ($parentSet as $parentKey => $flag) {
            if (isset($reachable[$parentKey])) {
               $matchedParents[$parentKey] = true;
            }
         }
         if ($matchedParents === []) {
            continue;
         }
         $queue = [$rootTrait];
         /** @var array<string,true> $seenTraits */
         $seenTraits = [];
         while ($queue !== []) {
            $trait = array_pop($queue);
            if ($trait === '' || isset($seenTraits[$trait])) {
               continue;
            }
            $seenTraits[$trait] = true;
            $this->targets[self::shorten($trait)] = true;
            foreach ($matchedParents as $parentKey => $flag) {
               $this->anonymousConsumers[$trait][$parentKey] = true;
            }
            foreach ($this->traits[$trait] ?? [] as $nested) {
               if ($nested !== '' && isset($seenTraits[$nested]) === false) {
                  $queue[] = $nested;
               }
            }
         }
      }
   }

   /**
    * Tokenize and extract declarations, inheritance edges and trait `use` edges
    * from one PHP source string.
    */
   private function parse (string $file, string $source): void
   {
      $tokens = token_get_all($source);
      $count = count($tokens);
      $Context = new Context($tokens);

      // ! Map each class-like declaration's exact opening `{` token index so
      //   closures inside anonymous class constructor arguments never steal it
      /** @var array<int,array{fqcn:null|string,parent:null|string,isTrait:bool}> $pending */
      $pending = [];
      /** @var array<int,null|array{fqcn:null|string,parent:null|string,isTrait:bool}> $frames */
      $frames = [];
      /** @var array<int,array{fqcn:null|string,parent:null|string,isTrait:bool,depth:int}> $classes */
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
                  $classes[] = [
                     'fqcn'    => $classMeta['fqcn'],
                     'parent'  => $classMeta['parent'],
                     'isTrait' => $classMeta['isTrait'],
                     'depth'   => count($frames),
                  ];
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

         // @ Class-like declaration (named or anonymous)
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
            if ($fqcn !== null && $parent !== null) {
               $this->parents[strtolower($fqcn)] = strtolower($parent);
            }
            if ($fqcn !== null && $token[0] === T_TRAIT) {
               $this->definedTraits[strtolower($fqcn)] = true;
            }
            $brace = $this->open($tokens, $scanFrom, $count);
            if ($brace !== -1) {
               $pending[$brace] = [
                  'fqcn'    => $fqcn,
                  'parent'  => $parent,
                  'isTrait' => $token[0] === T_TRAIT,
               ];
            }
            continue;
         }

         // @ Class/trait-body `use TraitA, TraitB;` (strict boundary + syntax check, R2S-03)
         if ($token[0] === T_USE && $classes !== []) {
            $owner = $classes[count($classes) - 1];
            if (count($frames) === $owner['depth'] && self::accept($tokens, $i, $count)) {
               if ($owner['fqcn'] !== null) {
                  $i = self::mix(
                     $tokens,
                     $i,
                     $count,
                     $Context,
                     strtolower($owner['fqcn']),
                     $this->traits,
                     $this->aliases,
                     $this->excluded
                  );
               }
               else {
                  // ! Anonymous class: record referenced traits for Stage 1c without polluting `$traits` (R3S-03)
                  $anonTraits = [];
                  $anonAliases = [];
                  $anonExcluded = [];
                  $i = self::mix(
                     $tokens,
                     $i,
                     $count,
                     $Context,
                     '__anon',
                     $anonTraits,
                     $anonAliases,
                     $anonExcluded
                  );
                  foreach ($anonTraits['__anon'] ?? [] as $traitFqcn) {
                     if ($traitFqcn !== '') {
                        $this->referencedTraits[$traitFqcn] = true;
                        if ($owner['parent'] !== null) {
                           $this->anonymousParents[$traitFqcn][strtolower($owner['parent'])] = true;
                        }
                     }
                  }
               }
               continue;
            }
         }

         // @ Method declaration directly inside a named class-like body
         if ($token[0] === T_FUNCTION && $classes !== []) {
            $owner = $classes[count($classes) - 1];
            if ($owner['fqcn'] === null || count($frames) !== $owner['depth']) {
               continue;
            }

            $nameIndex = $this->advance($tokens, $i, $count);
            if ($nameIndex === -1) {
               continue;
            }
            // ! Return-by-reference `function &name (...)` (PHP 8.1+ T_AMPERSAND_*)
            if ($this->reference($tokens[$nameIndex] ?? null)) {
               $nameIndex = $this->advance($tokens, $nameIndex, $count);
            }
            $nameToken = $tokens[$nameIndex] ?? null;
            if (is_array($nameToken) === false || $nameToken[0] === T_VARIABLE) {
               continue;
            }

            $open = $this->advance($tokens, $nameIndex, $count);
            if ($open === -1 || ($tokens[$open] ?? null) !== '(') {
               continue;
            }

            $classKey = strtolower($owner['fqcn']);
            $methodName = $nameToken[1];
            $methodKey = strtolower($methodName);
            $this->methods[$classKey][$methodKey] = true;

            $close = $this->collect(
               $tokens,
               $open,
               $count,
               $Context,
               $owner['fqcn'],
               $owner['parent'],
               $owner['isTrait'],
               $methodName,
               $file
            );
            $i = $close;
         }
      }
   }

   /**
    * Tell whether a class/trait-body `T_USE` token at `$i` opens a genuine
    * trait `use` statement (`use TraitA, TraitB;` or `use TraitA { ... }`),
    * never a typed class constant (`public const string use = ...`), enum case
    * (`case use;`), method name, or named argument (`use:`).
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   public static function accept (array $tokens, int $i, int $count): bool
   {
      // ! Previous significant token MUST be a class-body statement boundary
      $prev = -1;
      for ($j = $i - 1; $j >= 0; $j--) {
         $piece = $tokens[$j];
         if (is_array($piece) && ($piece[0] === T_WHITESPACE || $piece[0] === T_COMMENT || $piece[0] === T_DOC_COMMENT)) {
            continue;
         }
         $prev = $j;
         break;
      }
      if ($prev === -1) {
         return false;
      }
      $prevToken = $tokens[$prev];
      if ($prevToken !== '{' && $prevToken !== ';' && $prevToken !== '}') {
         return false;
      }

      // ! Next significant token MUST be a trait name, followed by `,`, `;` or `{`
      $next = -1;
      for ($j = $i + 1; $j < $count; $j++) {
         $piece = $tokens[$j];
         if (is_array($piece) && ($piece[0] === T_WHITESPACE || $piece[0] === T_COMMENT || $piece[0] === T_DOC_COMMENT)) {
            continue;
         }
         $next = $j;
         break;
      }
      $nextToken = $tokens[$next] ?? null;
      if ($next === -1 || is_array($nextToken) === false
         || ($nextToken[0] !== T_STRING && $nextToken[0] !== T_NAME_QUALIFIED
            && $nextToken[0] !== T_NAME_FULLY_QUALIFIED && $nextToken[0] !== T_NAME_RELATIVE)
      ) {
         return false;
      }

      for ($j = $next + 1; $j < $count; $j++) {
         $piece = $tokens[$j];
         if (is_array($piece) && ($piece[0] === T_WHITESPACE || $piece[0] === T_COMMENT || $piece[0] === T_DOC_COMMENT)) {
            continue;
         }

         return $piece === ',' || $piece === ';' || $piece === '{';
      }

      return false;
   }

   /**
    * Parse a class/trait-body `use` statement (`use A, B;` or `use A, B { ... }`),
    * recording mixed traits, `as` method aliases and `insteadof` conflict exclusions.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    * @param array<string,array<int,string>> $traits
    * @param array<string,array<string,array{array<int,string>,string}>> $aliases
    * @param array<string,array<string,array<string,true>>> $excluded
    *
    * @return int Index of terminating `;` or `}`
    */
   public static function mix (
      array $tokens,
      int $start,
      int $count,
      Context $Context,
      string $ownerKey,
      array &$traits,
      array &$aliases,
      array &$excluded
   ): int
   {
      /** @var array<int,string> $usedInStatement */
      $usedInStatement = [];

      for ($i = $start + 1; $i < $count; $i++) {
         $token = $tokens[$i];
         if (is_array($token) && ($token[0] === T_WHITESPACE || $token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
            continue;
         }
         if ($token === ';') {
            return $i;
         }
         if ($token === '{') {
            $depth = 1;
            /** @var array<int,array{int,array{int,string,int}|string}> $statement */
            $statement = [];
            for ($j = $i + 1; $j < $count; $j++) {
               $piece = $tokens[$j];
               if (is_array($piece) && ($piece[0] === T_WHITESPACE || $piece[0] === T_COMMENT || $piece[0] === T_DOC_COMMENT)) {
                  continue;
               }
               if ($piece === '{') {
                  $depth++;
                  continue;
               }
               if ($piece === '}') {
                  $depth--;
                  if ($depth === 0) {
                     return $j;
                  }
                  continue;
               }
               if ($depth !== 1) {
                  continue;
               }
               if ($piece === ';') {
                  self::adapt($statement, $Context, $ownerKey, $usedInStatement, $aliases, $excluded);
                  $statement = [];
                  continue;
               }
               $statement[] = [$j, $piece];
            }

            return $count - 1;
         }
         if (is_array($token)
            && ($token[0] === T_STRING || $token[0] === T_NAME_QUALIFIED
               || $token[0] === T_NAME_FULLY_QUALIFIED || $token[0] === T_NAME_RELATIVE)
         ) {
            $traitFqcn = strtolower($Context->resolve($token[1], $token[0], $i));
            $traits[$ownerKey][] = $traitFqcn;
            $usedInStatement[] = $traitFqcn;
         }
      }

      return $count - 1;
   }

   /**
    * Parse one adaptation statement inside a trait `use ... { ... }` block
    * (`Winner::m insteadof Loser;` or `[Trait::]m as [visibility] alias;`).
    *
    * @param array<int,array{int,array{int,string,int}|string}> $statement
    * @param array<int,string> $usedInStatement
    * @param array<string,array<string,array{array<int,string>,string}>> $aliases
    * @param array<string,array<string,array<string,true>>> $excluded
    */
   private static function adapt (
      array $statement,
      Context $Context,
      string $ownerKey,
      array $usedInStatement,
      array &$aliases,
      array &$excluded
   ): void
   {
      $length = count($statement);
      if ($length < 3) {
         return;
      }

      // ! Determine operator position structurally (R3S-02: supports semi-reserved method names `as` / `insteadof`)
      $second = $statement[1][1] ?? null;
      $operatorIndex = (is_array($second) && $second[0] === T_PAAMAYIM_NEKUDOTAYIM) ? 3 : 1;
      $operatorToken = $statement[$operatorIndex][1] ?? null;
      if (is_array($operatorToken) === false
         || ($operatorToken[0] !== T_INSTEADOF && $operatorToken[0] !== T_AS)
      ) {
         return;
      }
      $operatorKind = $operatorToken[0];

      // # Conflict resolution: `Winner::method insteadof Loser1, Loser2;`
      if ($operatorKind === T_INSTEADOF) {
         if ($operatorIndex !== 3) {
            return;
         }
         $sep = $statement[1][1];
         $methodTok = $statement[2][1];
         if (is_array($sep) === false || $sep[0] !== T_PAAMAYIM_NEKUDOTAYIM
            || is_array($methodTok) === false || $methodTok[0] === T_VARIABLE
         ) {
            return;
         }
         $methodKey = strtolower($methodTok[1]);
         for ($k = $operatorIndex + 1; $k < $length; $k++) {
            [$tokIdx, $tok] = $statement[$k];
            if (is_array($tok)
               && ($tok[0] === T_STRING || $tok[0] === T_NAME_QUALIFIED
                  || $tok[0] === T_NAME_FULLY_QUALIFIED || $tok[0] === T_NAME_RELATIVE)
            ) {
               $loser = strtolower($Context->resolve($tok[1], $tok[0], $tokIdx));
               $excluded[$ownerKey][$methodKey][$loser] = true;
            }
         }
         return;
      }

      // # Method alias / visibility: `[Trait::]method as [public|protected|private|final] [alias];`
      $targets = [];
      $origMethod = '';
      if ($operatorIndex === 3) {
         [$traitIdx, $traitTok] = $statement[0];
         $sep = $statement[1][1];
         $methodTok = $statement[2][1];
         if (is_array($traitTok) === false
            || ($traitTok[0] !== T_STRING && $traitTok[0] !== T_NAME_QUALIFIED
               && $traitTok[0] !== T_NAME_FULLY_QUALIFIED && $traitTok[0] !== T_NAME_RELATIVE)
            || is_array($sep) === false || $sep[0] !== T_PAAMAYIM_NEKUDOTAYIM
            || is_array($methodTok) === false || $methodTok[0] === T_VARIABLE
         ) {
            return;
         }
         $targets = [strtolower($Context->resolve($traitTok[1], $traitTok[0], $traitIdx))];
         $origMethod = strtolower($methodTok[1]);
      }
      else {
         $methodTok = $statement[0][1];
         if (is_array($methodTok) === false || $methodTok[0] === T_VARIABLE) {
            return;
         }
         $targets = $usedInStatement;
         $origMethod = strtolower($methodTok[1]);
      }

      // ! PHP trait `as` allows at most one leading visibility/final modifier (R4S-02)
      $aliasIndex = $operatorIndex + 1;
      $first = $statement[$aliasIndex][1] ?? null;
      if (is_array($first)
         && ($first[0] === T_PUBLIC || $first[0] === T_PROTECTED || $first[0] === T_PRIVATE || $first[0] === T_FINAL)
      ) {
         $aliasIndex++;
      }
      $aliasTok = $statement[$aliasIndex][1] ?? null;
      if (is_array($aliasTok) && $aliasTok[0] !== T_VARIABLE) {
         $aliasKey = strtolower($aliasTok[1]);
         $aliases[$ownerKey][$aliasKey] = [$targets, $origMethod];
      }
   }

   /**
    * Parse a method's parameter list starting at `(` and record any parameters
    * marked with `#[Relaxation]`.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    *
    * @return int Index of the matching `)`
    */
   private function collect (
      array $tokens,
      int $open,
      int $count,
      Context $Context,
      string $class,
      null|string $parent,
      bool $isTrait,
      string $method,
      string $file
   ): int
   {
      $parenDepth = 0;
      $bracketDepth = 0;
      $curlyDepth = 0;

      $position = 0;
      $marked = false;
      $description = '';
      $paramName = null;
      $paramLine = 0;
      $hasDefault = false;
      $readingDefault = false;
      $defaultPosition = $open;
      /** @var array<int,array{int,string,int}|string> $defaultTokens */
      $defaultTokens = [];

      $classKey = strtolower($class);
      $methodKey = strtolower($method);

      // @@
      for ($i = $open; $i < $count; $i++) {
         $token = $tokens[$i];

         if ($token === '(') {
            $parenDepth++;
            if ($parenDepth === 1) {
               continue;
            }
            if ($readingDefault) {
               $defaultTokens[] = $token;
            }
            continue;
         }

         if ($token === ')') {
            $parenDepth--;
            if ($parenDepth === 0) {
               if ($marked && $paramName !== null) {
                  $this->record(
                     $classKey,
                     $methodKey,
                     $class,
                     $method,
                     $paramName,
                     $position,
                     $hasDefault ? Expression::normalize($defaultTokens, $Context, $defaultPosition, $class, $parent) : null,
                     $description,
                     $file,
                     $paramLine,
                     $isTrait
                  );
               }

               return $i;
            }
            if ($readingDefault) {
               $defaultTokens[] = $token;
            }
            continue;
         }

         // ! Parameter separator at top depth of the parameter list
         if ($token === ',' && $parenDepth === 1 && $bracketDepth === 0 && $curlyDepth === 0) {
            if ($marked && $paramName !== null) {
               $this->record(
                  $classKey,
                  $methodKey,
                  $class,
                  $method,
                  $paramName,
                  $position,
                  $hasDefault ? Expression::normalize($defaultTokens, $Context, $defaultPosition, $class, $parent) : null,
                  $description,
                  $file,
                  $paramLine,
                  $isTrait
               );
            }
            $position++;
            $marked = false;
            $description = '';
            $paramName = null;
            $paramLine = 0;
            $hasDefault = false;
            $readingDefault = false;
            $defaultTokens = [];
            continue;
         }

         if ($readingDefault) {
            // ? PHP 8.4+ promoted property hook block `{ get ...; set ...; }` after a constant default
            if ($token === '{' && $parenDepth === 1 && $bracketDepth === 0 && $curlyDepth === 0
               && $this->compound($defaultTokens) === false
            ) {
               $readingDefault = false;
               $curlyDepth++;
               continue;
            }

            if ($token === '[' || (is_array($token) && $token[0] === T_ATTRIBUTE)) {
               $bracketDepth++;
            }
            else if ($token === ']') {
               $bracketDepth--;
            }
            else if ($token === '{' || (is_array($token) && ($token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES))) {
               $curlyDepth++;
            }
            else if ($token === '}') {
               $curlyDepth--;
            }
            $defaultTokens[] = $token;
            continue;
         }

         // @ Parameter attribute group `#[...]` before the parameter variable
         if ($parenDepth === 1 && $bracketDepth === 0 && $curlyDepth === 0
            && is_array($token) && $token[0] === T_ATTRIBUTE
         ) {
            [$attrEnd, $found, $attrDescription] = $this->inspect($tokens, $i, $count, $Context);
            if ($found) {
               $marked = true;
               if ($attrDescription !== '') {
                  $description = $attrDescription;
               }
            }
            $i = $attrEnd;
            continue;
         }

         if ($parenDepth === 1 && $bracketDepth === 0 && $curlyDepth === 0) {
            if (is_array($token) && $token[0] === T_VARIABLE && $paramName === null) {
               $paramName = ltrim($token[1], '$');
               $paramLine = $token[2];
               continue;
            }
            if ($token === '=' && $paramName !== null && $hasDefault === false) {
               $hasDefault = true;
               $readingDefault = true;
               $defaultPosition = $i;
               $defaultTokens = [];
               continue;
            }
         }

         if ($token === '[' || (is_array($token) && $token[0] === T_ATTRIBUTE)) {
            $bracketDepth++;
         }
         else if ($token === ']') {
            $bracketDepth--;
         }
         else if ($token === '{' || (is_array($token) && ($token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES))) {
            $curlyDepth++;
         }
         else if ($token === '}') {
            $curlyDepth--;
         }
      }

      // :
      return $count - 1;
   }

   /**
    * Tell whether a default value token list opens a closure, anonymous class
    * or `match (...)` expression whose own `{ ... }` is part of the default
    * rather than a PHP 8.4+ property hook block (ignoring `::class`, `::MATCH`,
    * `::FUNCTION` constant fetches, R2S-06).
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private function compound (array $tokens): bool
   {
      $total = count($tokens);

      for ($i = 0; $i < $total; $i++) {
         $token = $tokens[$i];
         if (is_array($token) === false) {
            continue;
         }
         if ($token[0] !== T_FUNCTION && $token[0] !== T_CLASS && $token[0] !== T_MATCH) {
            continue;
         }

         // ? Member or class-constant fetch (`Driver::class`, `self::MATCH`, `self::FUNCTION`)
         $prev = $this->rewind($tokens, $i);
         if ($prev !== -1) {
            $prevToken = $tokens[$prev];
            if (is_array($prevToken)
               && ($prevToken[0] === T_PAAMAYIM_NEKUDOTAYIM
                  || $prevToken[0] === T_OBJECT_OPERATOR
                  || $prevToken[0] === T_NULLSAFE_OBJECT_OPERATOR)
            ) {
               continue;
            }
         }

         if ($token[0] === T_CLASS) {
            if ($this->anonymize($tokens, $i)) {
               return true;
            }
            continue;
         }

         $next = $this->advance($tokens, $i, $total);
         $nextToken = $tokens[$next] ?? null;
         if ($token[0] === T_MATCH && $nextToken === '(') {
            return true;
         }
         if ($token[0] === T_FUNCTION && ($nextToken === '(' || $this->reference($nextToken))) {
            return true;
         }
      }

      return false;
   }

   /**
    * Store one marked parameter entry in the index, deduplicating by `(class, method, name)`.
    */
   private function record (
      string $classKey,
      string $methodKey,
      string $class,
      string $method,
      string $name,
      int $position,
      null|string $default,
      string $description,
      string $file,
      int $line,
      bool $isTrait
   ): void
   {
      $Entry = new Entry(
         class: $class,
         method: $method,
         name: $name,
         position: $position,
         default: $default,
         description: $description,
         file: $file,
         line: $line
      );

      if (isset($this->Entries[$classKey][$methodKey][$name]) === false) {
         $this->count++;
      }
      $this->Entries[$classKey][$methodKey][$name] = $Entry;
      $this->targets[self::shorten($classKey)] = true;
      if ($isTrait) {
         $this->markedTraits[$classKey] = true;
      }
   }

   /**
    * Inspect a `#[ ... ]` attribute group starting at `$start` for `Bootgly\ABI\Syntax\Relaxation`.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    *
    * @return array{int,bool,string} End token index, whether `#[Relaxation]` matched, optional description
    */
   private function inspect (array $tokens, int $start, int $count, Context $Context): array
   {
      // ! Locate matching `]`
      $bracketDepth = 1;
      $end = $start;
      for ($i = $start + 1; $i < $count; $i++) {
         $token = $tokens[$i];
         if ($token === '[' || (is_array($token) && $token[0] === T_ATTRIBUTE)) {
            $bracketDepth++;
         }
         else if ($token === ']') {
            $bracketDepth--;
            if ($bracketDepth === 0) {
               $end = $i;
               break;
            }
         }
      }

      // @ Walk top-level comma-separated attributes inside `#[ ... ]`
      $found = false;
      $description = '';
      $parenDepth = 0;
      $innerBrackets = 0;
      $expectName = true;

      for ($i = $start + 1; $i < $end; $i++) {
         $token = $tokens[$i];
         if ($this->skip($token)) {
            continue;
         }

         if ($token === '(') {
            $parenDepth++;
            continue;
         }
         if ($token === ')') {
            $parenDepth--;
            continue;
         }
         if ($token === '[' || (is_array($token) && $token[0] === T_ATTRIBUTE)) {
            $innerBrackets++;
            continue;
         }
         if ($token === ']') {
            $innerBrackets--;
            continue;
         }

         if ($token === ',' && $parenDepth === 0 && $innerBrackets === 0) {
            $expectName = true;
            continue;
         }

         if ($expectName && $parenDepth === 0 && $innerBrackets === 0 && is_array($token)
            && ($token[0] === T_STRING || $token[0] === T_NAME_QUALIFIED
               || $token[0] === T_NAME_FULLY_QUALIFIED || $token[0] === T_NAME_RELATIVE)
         ) {
            $expectName = false;
            $resolved = $Context->resolve($token[1], $token[0], $i);
            if (strcasecmp($resolved, Relaxation::class) === 0) {
               $found = true;
               $next = $this->advance($tokens, $i, $end);
               if ($next !== -1 && ($tokens[$next] ?? null) === '(') {
                  $description = $this->describe($tokens, $next, $end);
               }
            }
         }
      }

      // :
      return [$end, $found, $description];
   }

   /**
    * Extract an optional literal description string from `#[Relaxation('...')]`
    * or `#[Relaxation(description: '...')]`.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private function describe (array $tokens, int $open, int $limit): string
   {
      $cursor = $this->advance($tokens, $open, $limit);
      if ($cursor === -1) {
         return '';
      }

      // ! Optional named argument label `description:`
      $token = $tokens[$cursor];
      if (is_array($token) && $token[0] === T_STRING && $token[1] === 'description') {
         $colon = $this->advance($tokens, $cursor, $limit);
         if ($colon !== -1 && ($tokens[$colon] ?? null) === ':') {
            $cursor = $this->advance($tokens, $colon, $limit);
            if ($cursor === -1) {
               return '';
            }
            $token = $tokens[$cursor];
         }
      }

      if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
         return Expression::decode($token[1]) ?? '';
      }

      return '';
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
    * Tell whether a keyword at `$i` is a genuine class-like declaration or
    * trait `use` statement (never a named arg `class:`/`use:`, return-by-ref
    * `function &class()`, member access, or typed class constant).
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
    * Lowercased short name of a canonical FQCN.
    */
   private static function shorten (string $classKey): string
   {
      $slash = strrpos($classKey, '\\');

      return $slash === false ? $classKey : substr($classKey, $slash + 1);
   }

   /**
    * Whether a token is whitespace or a comment.
    *
    * @param array{int,string,int}|string $token
    */
   private function skip (array|string $token): bool
   {
      return is_array($token)
         && ($token[0] === T_WHITESPACE || $token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT);
   }

   /**
    * Previous significant token index, or -1.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private function rewind (array $tokens, int $i): int
   {
      for ($j = $i - 1; $j >= 0; $j--) {
         if ($this->skip($tokens[$j]) === false) {
            return $j;
         }
      }

      return -1;
   }

   /**
    * Next significant token index before `$limit`, or -1.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private function advance (array $tokens, int $i, int $limit): int
   {
      for ($j = $i + 1; $j < $limit; $j++) {
         if ($this->skip($tokens[$j]) === false) {
            return $j;
         }
      }

      return -1;
   }
}
