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


use function array_flip;
use function array_keys;
use function array_pop;
use function array_search;
use function array_slice;
use function count;
use function explode;
use function implode;
use function ltrim;
use function ord;
use function preg_match;
use function str_contains;
use function strlen;
use function strpos;
use function strrpos;
use function substr;
use function usort;
use Closure;
use Throwable;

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
 * Pure-PHP proto3 import loader, symbol resolver, and semantic validator.
 *
 * Enforces safe relative import paths (rejecting traversal, absolute paths,
 * drive prefixes, backslashes, and control bytes BEFORE invoking `$Load`),
 * detects circular imports, applies exact protobuf lexical scoping rules
 * (including partial-prefix shadowing and `import` vs `import public`
 * visibility), enforces proto3 C++ enum value scoping, and validates all
 * message, map, enum, reserved (O(log R) binary search + O(1) hash lookup),
 * and RPC invariants.
 *
 * @internal
 */
final class Resolver
{
   /**
    * All 15 proto3 scalar type names.
    *
    * @var array<string,true>
    */
   private const array SCALARS = [
      'double' => true,
      'float' => true,
      'int64' => true,
      'uint64' => true,
      'int32' => true,
      'fixed64' => true,
      'fixed32' => true,
      'bool' => true,
      'string' => true,
      'bytes' => true,
      'uint32' => true,
      'sfixed32' => true,
      'sfixed64' => true,
      'sint32' => true,
      'sint64' => true,
   ];
   /**
    * All 12 valid proto3 `map` key scalar types.
    *
    * @var array<string,true>
    */
   private const array MAP_KEYS = [
      'int32' => true,
      'int64' => true,
      'uint32' => true,
      'uint64' => true,
      'sint32' => true,
      'sint64' => true,
      'fixed32' => true,
      'fixed64' => true,
      'sfixed32' => true,
      'sfixed64' => true,
      'bool' => true,
      'string' => true,
   ];
   /**
    * Non-packable proto3 scalar types.
    *
    * @var array<string,true>
    */
   private const array UNPACKABLE = [
      'string' => true,
      'bytes' => true,
   ];

   // * Data
   /** @var Closure(string):string */
   private readonly Closure $Load;
   /** Maximum bytes per loaded `.proto` file. */
   private readonly int $maxBytes;
   /** Maximum nesting/import recursion depth. */
   private readonly int $maxDepth;
   /** Maximum number of transitive imported `.proto` files (excluding entry). */
   private readonly int $maxImports;
   /** Maximum token count per `.proto` file. */
   private readonly int $maxTokens;

   // * Metadata
   /**
    * Parsed raw documents keyed by normalized relative path.
    *
    * @var array<string,Document>
    */
   private array $Documents = [];
   /**
    * Deterministic topological load order (dependencies first, entry last).
    *
    * @var list<string>
    */
   private array $order = [];
   /**
    * Active import recursion stack for cycle detection.
    *
    * @var list<string>
    */
   private array $stack = [];
   /**
    * Global registry of declared symbols (`fqName => [kind, file, line, column]`).
    *
    * @var array<string,array{kind:'enum'|'message'|'service',file:string,line:int,column:int}>
    */
   private array $symbols = [];
   /**
    * Symbols declared per file (`file => array<fqName, 'enum'|'message'|'service'>`).
    *
    * @var array<string,array<string,'enum'|'message'|'service'>>
    */
   private array $declared = [];
   /**
    * Proto3 C++ enum-value scoping map (`enclosingScope => array<valueName, array{enum:string,file:string,line:int}>`).
    *
    * @var array<string,array<string,array{enum:string,file:string,line:int}>>
    */
   private array $enumValues = [];
   /**
    * Cached `import public` transitive file closures per file.
    *
    * @var array<string,array<string,true>>
    */
   private array $publics = [];


   /**
    * @param Closure(string):string $Load Safe relative-path `.proto` loader.
    * @param int $maxBytes Maximum bytes per `.proto` file.
    * @param int $maxDepth Maximum nesting/import depth.
    * @param int $maxImports Maximum transitive imported files.
    * @param int $maxTokens Maximum token count per `.proto` file.
    */
   private function __construct (
      Closure $Load,
      int $maxBytes,
      int $maxDepth,
      int $maxImports,
      int $maxTokens,
   )
   {
      // * Data
      $this->Load = $Load;
      $this->maxBytes = $maxBytes;
      $this->maxDepth = $maxDepth;
      $this->maxImports = $maxImports;
      $this->maxTokens = $maxTokens;
   }

   /**
    * Resolve an entry `.proto` file and all transitive imports into validated,
    * fully-resolved `AST\Document` objects in deterministic topological order.
    *
    * @param string $entry Relative entry `.proto` path.
    * @param Closure(string):string $Load Loader receiving safe normalized relative paths.
    * @param int $maxBytes Maximum bytes per `.proto` file.
    * @param int $maxDepth Maximum message/import recursion depth.
    * @param int $maxImports Maximum transitive imported files (excluding entry).
    * @param int $maxTokens Maximum token count per `.proto` file.
    *
    * @return array<string,Document>
    *
    * @throws Fault On path escape, circular/missing/excess imports, or semantic violations.
    */
   public static function resolve (
      string $entry,
      Closure $Load,
      int $maxBytes = 1_048_576,
      int $maxDepth = 64,
      int $maxImports = 128,
      int $maxTokens = Lexer::MAX_TOKENS,
   ): array
   {
      if ($maxDepth < 1) {
         throw new Fault(
            Kinds::DepthExceeded,
            "Maximum proto depth must be at least 1 ({$maxDepth}).",
            $entry,
         );
      }
      if ($maxImports < 0) {
         throw new Fault(
            Kinds::ImportLimit,
            "Maximum proto imports cannot be negative ({$maxImports}).",
            $entry,
         );
      }

      $normalizedEntry = self::normalize($entry, $entry, 0, 0);

      $Resolver = new self($Load, $maxBytes, $maxDepth, $maxImports, $maxTokens);
      $Resolver->load($normalizedEntry, '', 0, 0, isEntry: true);
      $Resolver->index();

      /** @var array<string,Document> $Resolved */
      $Resolved = [];
      foreach ($Resolver->order as $path) {
         $Resolved[$path] = $Resolver->bind($Resolver->Documents[$path]);
      }

      // :
      return $Resolved;
   }

   /**
    * Validate and normalize a relative `.proto` import/entry path before it can
    * ever reach a loader callback.
    */
   public static function normalize (
      string $path,
      string $source = '',
      int $line = 0,
      int $column = 0,
   ): string
   {
      // ? Empty, NUL, or control bytes
      if ($path === '') {
         throw new Fault(
            Kinds::PathEscape,
            'Proto import path cannot be empty.',
            $source,
            $line,
            $column,
         );
      }
      $len = strlen($path);
      for ($i = 0; $i < $len; $i++) {
         $b = ord($path[$i]);
         if ($b < 0x20 || $b === 0x7F) {
            throw new Fault(
               Kinds::PathEscape,
               'Proto import path contains an illegal control byte.',
               $source,
               $line,
               $column,
            );
         }
      }

      // ? Backslashes, absolute paths, drive letters, URI schemes
      if (str_contains($path, '\\')) {
         throw new Fault(
            Kinds::PathEscape,
            "Proto import path '{$path}' must use forward slashes, not backslashes.",
            $source,
            $line,
            $column,
         );
      }
      if ($path[0] === '/' || preg_match('/^[A-Za-z]:/', $path) === 1 || str_contains($path, '://')) {
         throw new Fault(
            Kinds::PathEscape,
            "Proto import path '{$path}' must be a relative path.",
            $source,
            $line,
            $column,
         );
      }

      // ? Segment check: forbid `..` traversal and empty `//` segments
      $clean = [];
      foreach (explode('/', $path) as $segment) {
         if ($segment === '' || $segment === '..') {
            throw new Fault(
               Kinds::PathEscape,
               "Proto import path '{$path}' contains illegal traversal or empty segment.",
               $source,
               $line,
               $column,
            );
         }
         if ($segment === '.') {
            continue;
         }
         $clean[] = $segment;
      }

      if ($clean === []) {
         throw new Fault(
            Kinds::PathEscape,
            "Proto import path '{$path}' resolves to an empty path.",
            $source,
            $line,
            $column,
         );
      }

      // :
      return implode('/', $clean);
   }

   /**
    * Recursively load and parse `$path` and its transitive imports.
    */
   private function load (
      string $path,
      string $parentFile,
      int $line,
      int $column,
      bool $isEntry,
   ): void
   {
      // ? Detect circular import cycle via active recursion stack
      $cycleAt = array_search($path, $this->stack, true);
      if ($cycleAt !== false) {
         $cycle = [...array_slice($this->stack, (int) $cycleAt), $path];
         throw new Fault(
            Kinds::CircularImport,
            'Circular import detected: ' . implode(' -> ', $cycle) . '.',
            $parentFile !== '' ? $parentFile : $path,
            $line,
            $column,
         );
      }

      // ?: Already loaded and ordered
      if (isSet($this->Documents[$path])) {
         return;
      }

      // ? Enforce import depth & total transitive import count
      if (count($this->stack) + 1 > $this->maxDepth) {
         throw new Fault(
            Kinds::DepthExceeded,
            "Import chain depth exceeds limit of {$this->maxDepth} at '{$path}'.",
            $parentFile !== '' ? $parentFile : $path,
            $line,
            $column,
         );
      }
      if ($isEntry === false && count($this->Documents) > $this->maxImports) {
         throw new Fault(
            Kinds::ImportLimit,
            "Transitive import count exceeds limit of {$this->maxImports} at '{$path}'.",
            $parentFile,
            $line,
            $column,
         );
      }

      // @ Load source text through caller-provided reader seam
      try {
         $source = ($this->Load)($path);
      }
      catch (Fault $Fault) {
         throw $Fault;
      }
      catch (Throwable $Error) {
         throw new Fault(
            Kinds::ImportNotFound,
            "Failed to load proto import '{$path}': {$Error->getMessage()}",
            $parentFile !== '' ? $parentFile : $path,
            $line,
            $column,
            $Error,
         );
      }

      $Document = Parser::parse($source, $path, $this->maxBytes, $this->maxDepth, $this->maxTokens);

      // ! Normalize every declared import path BEFORE recursing
      $normalizedImports = [];
      $normalizedLocations = [];
      foreach ($Document->imports as $idx => $import) {
         [$impLine, $impCol] = $Document->importLocations[$idx] ?? [0, 0];
         $normPath = self::normalize($import['path'], $path, $impLine, $impCol);
         $normalizedImports[] = [
            'path' => $normPath,
            'public' => $import['public'],
         ];
         $normalizedLocations[$idx] = [$impLine, $impCol];
      }

      $NormalizedDoc = new Document(
         name: $path,
         package: $Document->package,
         phpNamespace: $Document->phpNamespace,
         options: $Document->options,
         imports: $normalizedImports,
         Enums: $Document->Enums,
         Messages: $Document->Messages,
         Services: $Document->Services,
         importLocations: $normalizedLocations,
      );

      $this->Documents[$path] = $NormalizedDoc;
      $this->stack[] = $path;

      // @@ Load dependencies first so topological order is deterministic
      foreach ($normalizedImports as $idx => $import) {
         [$impLine, $impCol] = $normalizedLocations[$idx];
         $this->load($import['path'], $path, $impLine, $impCol, isEntry: false);
      }

      array_pop($this->stack);
      $this->order[] = $path;
   }

   /**
    * Build the global, per-file, and C++ enum-value symbol tables while
    * rejecting duplicate symbols and sibling enum value collisions.
    */
   private function index (): void
   {
      foreach ($this->order as $path) {
         $Doc = $this->Documents[$path];
         $this->declared[$path] = [];

         foreach ($Doc->Enums as $Enum) {
            $this->register($Enum->fullName, 'enum', $path, $Enum->line, $Enum->column);
            $this->enroll($Enum, $Doc->package, $path);
         }
         foreach ($Doc->Messages as $Message) {
            $this->collect($Message, $path);
         }
         foreach ($Doc->Services as $Service) {
            $this->register($Service->fullName, 'service', $path, $Service->line, $Service->column);
         }
      }

      foreach ($this->order as $path) {
         $this->publics[$path] = $this->propagate($path);
      }
   }

   /**
    * Recursively register a message and all nested enums/messages.
    */
   private function collect (Message $Message, string $file): void
   {
      $this->register($Message->fullName, 'message', $file, $Message->line, $Message->column);

      foreach ($Message->Enums as $Enum) {
         $this->register($Enum->fullName, 'enum', $file, $Enum->line, $Enum->column);
         $this->enroll($Enum, $Message->fullName, $file);
      }
      foreach ($Message->Messages as $Nested) {
         $this->collect($Nested, $file);
      }
   }

   /**
    * Enforce proto3 C++ enum value scoping: sibling enums in the same
    * enclosing scope (`package` or parent `Message`) cannot declare the same
    * value identifier.
    */
   private function enroll (Enumeration $Enum, string $enclosingScope, string $file): void
   {
      $seenInSelf = [];
      foreach ($Enum->values as $entry) {
         $valName = $entry['name'];
         if (isSet($seenInSelf[$valName])) {
            continue; // Same-enum duplicate reported by validate()
         }
         $seenInSelf[$valName] = true;

         $prev = $this->enumValues[$enclosingScope][$valName] ?? null;
         if ($prev !== null) {
            throw new Fault(
               Kinds::InvalidEnum,
               "Enum value '{$valName}' in '{$Enum->fullName}' collides with sibling enum '{$prev['enum']}' ({$prev['file']}:{$prev['line']}) in the same scope.",
               $file,
               $Enum->line,
               $Enum->column,
            );
         }

         $this->enumValues[$enclosingScope][$valName] = [
            'enum' => $Enum->fullName,
            'file' => $file,
            'line' => $Enum->line,
         ];
      }
   }

   /**
    * Register a single fully-qualified symbol or fail on duplicate definition.
    *
    * @param 'enum'|'message'|'service' $kind
    */
   private function register (
      string $fullName,
      string $kind,
      string $file,
      int $line,
      int $column,
   ): void
   {
      if (isSet($this->symbols[$fullName])) {
         $existing = $this->symbols[$fullName];
         throw new Fault(
            Kinds::DuplicateSymbol,
            "Duplicate protobuf symbol '{$fullName}' (already defined in {$existing['file']}:{$existing['line']}).",
            $file,
            $line,
            $column,
         );
      }

      $this->symbols[$fullName] = [
         'kind' => $kind,
         'file' => $file,
         'line' => $line,
         'column' => $column,
      ];
      $this->declared[$file][$fullName] = $kind;
   }

   /**
    * Compute the transitive set of files re-exported via `import public` from `$path`.
    *
    * @return array<string,true>
    */
   private function propagate (string $path): array
   {
      if (isSet($this->publics[$path])) {
         return $this->publics[$path];
      }

      $visible = [$path => true];
      foreach ($this->Documents[$path]->imports as $import) {
         if ($import['public']) {
            foreach ($this->propagate($import['path']) as $pubFile => $_) {
               $visible[$pubFile] = true;
            }
         }
      }

      // :
      return $this->publics[$path] = $visible;
   }

   /**
    * Build the visible symbol map and visible lexical prefix set for `$Document`
    * (its own declarations + direct imports + `import public` closures).
    *
    * @return array{0:array<string,'enum'|'message'|'service'>,1:array<string,true>}
    */
   private function expose (Document $Document): array
   {
      $files = [$Document->name => true];
      foreach ($Document->imports as $import) {
         foreach ($this->publics[$import['path']] ?? [$import['path'] => true] as $visFile => $_) {
            $files[$visFile] = true;
         }
      }

      /** @var array<string,'enum'|'message'|'service'> $visible */
      $visible = [];
      /** @var array<string,true> $prefixes */
      $prefixes = [];

      foreach (array_keys($files) as $file) {
         $pkg = $this->Documents[$file]->package ?? '';
         if ($pkg !== '') {
            self::mark($prefixes, $pkg);
         }
         foreach ($this->declared[$file] ?? [] as $sym => $kind) {
            $visible[$sym] = $kind;
            self::mark($prefixes, $sym);
         }
      }

      // :
      return [$visible, $prefixes];
   }

   /**
    * Record `$dotted` and every dot-delimited prefix of `$dotted` in `$prefixes`.
    *
    * @param array<string,true> $prefixes
    */
   private static function mark (array &$prefixes, string $dotted): void
   {
      $cur = $dotted;
      while ($cur !== '' && isSet($prefixes[$cur]) === false) {
         $prefixes[$cur] = true;
         $cut = strrpos($cur, '.');
         if ($cut === false) {
            break;
         }
         $cur = substr($cur, 0, $cut);
      }
   }

   /**
    * Validate and resolve all enums, messages, and services in one `Document`.
    */
   private function bind (Document $Document): Document
   {
      [$visible, $prefixes] = $this->expose($Document);

      /** @var list<Enumeration> $Enums */
      $Enums = [];
      foreach ($Document->Enums as $Enum) {
         $this->validate($Enum, $Document->name);
         $Enums[] = $Enum;
      }

      /** @var list<Message> $Messages */
      $Messages = [];
      foreach ($Document->Messages as $Message) {
         $Messages[] = $this->walk($Message, $Document->name, $visible, $prefixes);
      }

      /** @var list<Service> $Services */
      $Services = [];
      foreach ($Document->Services as $Service) {
         $Services[] = $this->wire($Service, $Document->package, $Document->name, $visible, $prefixes);
      }

      // :
      return new Document(
         name: $Document->name,
         package: $Document->package,
         phpNamespace: $Document->phpNamespace,
         options: $Document->options,
         imports: $Document->imports,
         Enums: $Enums,
         Messages: $Messages,
         Services: $Services,
         importLocations: $Document->importLocations,
      );
   }

   /**
    * Validate all proto3 invariants on an `Enumeration` in O(V log R).
    */
   private function validate (Enumeration $Enum, string $file): void
   {
      if ($Enum->values === []) {
         throw new Fault(
            Kinds::InvalidEnum,
            "Enum '{$Enum->fullName}' must contain at least one value.",
            $file,
            $Enum->line,
            $Enum->column,
         );
      }

      // ? Proto3 rule: first enum value MUST be 0
      $first = $Enum->values[0];
      if ($first['number'] !== 0) {
         throw new Fault(
            Kinds::InvalidEnum,
            "Proto3 enum '{$Enum->fullName}' first value '{$first['name']}' must be 0 (got {$first['number']}).",
            $file,
            $Enum->line,
            $Enum->column,
         );
      }

      $reservedNameSet = array_flip($Enum->reservedNames);
      $reservedRanges = self::merge($Enum->reservedNumbers);
      $seenNames = [];
      $seenNumbers = [];

      foreach ($Enum->values as $entry) {
         $valName = $entry['name'];
         $valNum = $entry['number'];

         if (isSet($seenNames[$valName])) {
            throw new Fault(
               Kinds::InvalidEnum,
               "Duplicate enum value name '{$valName}' in '{$Enum->fullName}'.",
               $file,
               $Enum->line,
               $Enum->column,
            );
         }
         $seenNames[$valName] = true;

         if (isSet($seenNumbers[$valNum]) && $Enum->allowAlias === false) {
            throw new Fault(
               Kinds::InvalidEnum,
               "Duplicate enum value number {$valNum} for '{$valName}' in '{$Enum->fullName}' without `option allow_alias = true;`.",
               $file,
               $Enum->line,
               $Enum->column,
            );
         }
         $seenNumbers[$valNum] = true;

         if (isSet($reservedNameSet[$valName])) {
            throw new Fault(
               Kinds::InvalidEnum,
               "Enum value name '{$valName}' is reserved in '{$Enum->fullName}'.",
               $file,
               $Enum->line,
               $Enum->column,
            );
         }

         $hit = self::hit($reservedRanges, $valNum);
         if ($hit !== null) {
            throw new Fault(
               Kinds::InvalidEnum,
               "Enum value number {$valNum} ('{$valName}') falls in reserved range {$hit[0]}..{$hit[1]} of '{$Enum->fullName}'.",
               $file,
               $Enum->line,
               $Enum->column,
            );
         }
      }
   }

   /**
    * Validate and resolve a `Message` and all nested enums/messages.
    *
    * @param array<string,'enum'|'message'|'service'> $visible
    * @param array<string,true> $prefixes
    */
   private function walk (
      Message $Message,
      string $file,
      array $visible,
      array $prefixes,
   ): Message
   {
      $seenNumbers = [];
      $seenNames = [];
      $reservedNameSet = array_flip($Message->reservedNames);
      $reservedRanges = self::merge($Message->reservedNumbers);

      // @ Check nested enums
      /** @var list<Enumeration> $Enums */
      $Enums = [];
      foreach ($Message->Enums as $Enum) {
         $this->validate($Enum, $file);
         $Enums[] = $Enum;
      }

      // @ Resolve nested messages
      /** @var list<Message> $NestedMessages */
      $NestedMessages = [];
      foreach ($Message->Messages as $Nested) {
         $NestedMessages[] = $this->walk($Nested, $file, $visible, $prefixes);
      }

      // @ Resolve regular fields
      /** @var list<Field> $Fields */
      $Fields = [];
      foreach ($Message->Fields as $Field) {
         $this->check(
            $Message,
            $Field->name,
            $Field->number,
            $seenNames,
            $seenNumbers,
            $reservedNameSet,
            $reservedRanges,
            $file,
            $Field->line,
            $Field->column,
         );
         [$resolvedType, $resolvedKind] = $this->find(
            $Field->type,
            $Message->fullName,
            $visible,
            $prefixes,
            $file,
            $Field->line,
            $Field->column,
         );

         if ($Field->packed !== null) {
            if ($Field->repeated === false) {
               throw new Fault(
                  Kinds::InvalidOption,
                  "Field '{$Field->name}' in '{$Message->fullName}' cannot specify [packed] unless repeated.",
                  $file,
                  $Field->line,
                  $Field->column,
               );
            }
            if ($resolvedKind === 'message' || isSet(self::UNPACKABLE[$resolvedType])) {
               throw new Fault(
                  Kinds::InvalidOption,
                  "Repeated field '{$Field->name}' of non-packable type '{$resolvedType}' in '{$Message->fullName}' cannot specify [packed].",
                  $file,
                  $Field->line,
                  $Field->column,
               );
            }
         }

         $Fields[] = new Field(
            name: $Field->name,
            number: $Field->number,
            type: $Field->type,
            resolvedType: $resolvedType,
            resolvedKind: $resolvedKind,
            repeated: $Field->repeated,
            optional: $Field->optional,
            packed: $Field->packed,
            deprecated: $Field->deprecated,
            oneof: $Field->oneof,
            line: $Field->line,
            column: $Field->column,
         );
      }

      // @ Resolve map fields
      /** @var list<Map> $Maps */
      $Maps = [];
      foreach ($Message->Maps as $Map) {
         $this->check(
            $Message,
            $Map->name,
            $Map->number,
            $seenNames,
            $seenNumbers,
            $reservedNameSet,
            $reservedRanges,
            $file,
            $Map->line,
            $Map->column,
         );

         if (isSet(self::MAP_KEYS[$Map->keyType]) === false) {
            throw new Fault(
               Kinds::InvalidField,
               "Map field '{$Map->name}' in '{$Message->fullName}' uses illegal proto3 map key type '{$Map->keyType}'.",
               $file,
               $Map->line,
               $Map->column,
            );
         }

         [$resolvedValueType, $resolvedValueKind] = $this->find(
            $Map->valueType,
            $Message->fullName,
            $visible,
            $prefixes,
            $file,
            $Map->line,
            $Map->column,
         );

         $Maps[] = new Map(
            name: $Map->name,
            number: $Map->number,
            keyType: $Map->keyType,
            valueType: $Map->valueType,
            resolvedValueType: $resolvedValueType,
            resolvedValueKind: $resolvedValueKind,
            deprecated: $Map->deprecated,
            line: $Map->line,
            column: $Map->column,
         );
      }

      // @ Resolve oneof groups & their member fields
      /** @var list<OneOf> $OneOfs */
      $OneOfs = [];
      foreach ($Message->OneOfs as $OneOf) {
         if (isSet($seenNames[$OneOf->name])) {
            throw new Fault(
               Kinds::InvalidField,
               "Oneof name '{$OneOf->name}' collides with another field or oneof in '{$Message->fullName}'.",
               $file,
               $OneOf->line,
               $OneOf->column,
            );
         }
         $seenNames[$OneOf->name] = true;

         /** @var list<Field> $GroupFields */
         $GroupFields = [];
         foreach ($OneOf->Fields as $Field) {
            $this->check(
               $Message,
               $Field->name,
               $Field->number,
               $seenNames,
               $seenNumbers,
               $reservedNameSet,
               $reservedRanges,
               $file,
               $Field->line,
               $Field->column,
            );
            [$resolvedType, $resolvedKind] = $this->find(
               $Field->type,
               $Message->fullName,
               $visible,
               $prefixes,
               $file,
               $Field->line,
               $Field->column,
            );

            if ($Field->packed !== null) {
               throw new Fault(
                  Kinds::InvalidOption,
                  "Oneof field '{$Field->name}' in '{$Message->fullName}' cannot specify [packed].",
                  $file,
                  $Field->line,
                  $Field->column,
               );
            }

            $GroupFields[] = new Field(
               name: $Field->name,
               number: $Field->number,
               type: $Field->type,
               resolvedType: $resolvedType,
               resolvedKind: $resolvedKind,
               repeated: false,
               optional: false,
               packed: null,
               deprecated: $Field->deprecated,
               oneof: $OneOf->name,
               line: $Field->line,
               column: $Field->column,
            );
         }

         $OneOfs[] = new OneOf(
            name: $OneOf->name,
            Fields: $GroupFields,
            line: $OneOf->line,
            column: $OneOf->column,
         );
      }

      // :
      return new Message(
         name: $Message->name,
         fullName: $Message->fullName,
         Fields: $Fields,
         Maps: $Maps,
         OneOfs: $OneOfs,
         Messages: $NestedMessages,
         Enums: $Enums,
         reservedNumbers: $Message->reservedNumbers,
         reservedNames: $Message->reservedNames,
         line: $Message->line,
         column: $Message->column,
      );
   }

   /**
    * Validate field name/number uniqueness and reserved collisions in O(log R).
    *
    * @param array<string,true> $seenNames
    * @param array<int,true> $seenNumbers
    * @param array<string,int> $reservedNameSet
    * @param list<array{0:int,1:int}> $reservedRanges
    */
   private function check (
      Message $Message,
      string $name,
      int $number,
      array &$seenNames,
      array &$seenNumbers,
      array $reservedNameSet,
      array $reservedRanges,
      string $file,
      int $line,
      int $column,
   ): void
   {
      if (isSet($seenNumbers[$number])) {
         throw new Fault(
            Kinds::InvalidField,
            "Duplicate field number #{$number} on field '{$name}' in '{$Message->fullName}'.",
            $file,
            $line,
            $column,
         );
      }
      $seenNumbers[$number] = true;

      if (isSet($seenNames[$name])) {
         throw new Fault(
            Kinds::InvalidField,
            "Duplicate field name '{$name}' in '{$Message->fullName}'.",
            $file,
            $line,
            $column,
         );
      }
      $seenNames[$name] = true;

      if (isSet($reservedNameSet[$name])) {
         throw new Fault(
            Kinds::InvalidField,
            "Field name '{$name}' is reserved in '{$Message->fullName}'.",
            $file,
            $line,
            $column,
         );
      }

      $hit = self::hit($reservedRanges, $number);
      if ($hit !== null) {
         throw new Fault(
            Kinds::InvalidField,
            "Field number #{$number} ('{$name}') falls in reserved range {$hit[0]}..{$hit[1]} of '{$Message->fullName}'.",
            $file,
            $line,
            $column,
         );
      }
   }

   /**
    * Validate and resolve all RPC methods on a `Service`.
    *
    * @param array<string,'enum'|'message'|'service'> $visible
    * @param array<string,true> $prefixes
    */
   private function wire (
      Service $Service,
      string $package,
      string $file,
      array $visible,
      array $prefixes,
   ): Service
   {
      $seenMethods = [];
      /** @var list<Method> $Methods */
      $Methods = [];

      foreach ($Service->Methods as $Method) {
         if (isSet($seenMethods[$Method->name])) {
            throw new Fault(
               Kinds::DuplicateSymbol,
               "Duplicate RPC method '{$Method->name}' in service '{$Service->fullName}'.",
               $file,
               $Method->line,
               $Method->column,
            );
         }
         $seenMethods[$Method->name] = true;

         [$reqType, $reqKind] = $this->find($Method->requestType, $package, $visible, $prefixes, $file, $Method->line, $Method->column);
         if ($reqKind !== 'message') {
            throw new Fault(
               Kinds::InvalidField,
               "RPC '{$Service->fullName}.{$Method->name}' request type '{$Method->requestType}' must be a message (got {$reqKind}).",
               $file,
               $Method->line,
               $Method->column,
            );
         }

         [$resType, $resKind] = $this->find($Method->responseType, $package, $visible, $prefixes, $file, $Method->line, $Method->column);
         if ($resKind !== 'message') {
            throw new Fault(
               Kinds::InvalidField,
               "RPC '{$Service->fullName}.{$Method->name}' response type '{$Method->responseType}' must be a message (got {$resKind}).",
               $file,
               $Method->line,
               $Method->column,
            );
         }

         $Methods[] = new Method(
            name: $Method->name,
            requestType: $Method->requestType,
            resolvedRequest: $reqType,
            clientStreaming: $Method->clientStreaming,
            responseType: $Method->responseType,
            resolvedResponse: $resType,
            serverStreaming: $Method->serverStreaming,
            deprecated: $Method->deprecated,
            line: $Method->line,
            column: $Method->column,
         );
      }

      // :
      return new Service(
         name: $Service->name,
         fullName: $Service->fullName,
         Methods: $Methods,
         line: $Service->line,
         column: $Service->column,
      );
   }

   /**
    * Resolve a type reference using exact protobuf lexical scoping rules
    * (innermost scope outward, halting as soon as the leading segment matches
    * any visible symbol or package prefix — matching `protoc` shadowing).
    *
    * @param array<string,'enum'|'message'|'service'> $visible
    * @param array<string,true> $prefixes
    *
    * @return array{0:string,1:'enum'|'message'|'scalar'}
    */
   private function find (
      string $rawType,
      string $scope,
      array $visible,
      array $prefixes,
      string $file,
      int $line,
      int $column,
   ): array
   {
      // # Explicit global root lookup (`.pkg.Type`)
      if ($rawType !== '' && $rawType[0] === '.') {
         $candidate = ltrim($rawType, '.');
         $kind = $visible[$candidate] ?? null;
         if ($kind === 'message' || $kind === 'enum') {
            return [$candidate, $kind];
         }

         throw new Fault(
            Kinds::UnresolvedType,
            "Unresolved protobuf type '{$rawType}'.",
            $file,
            $line,
            $column,
         );
      }

      // # Built-in proto3 scalar type
      if (isSet(self::SCALARS[$rawType])) {
         return [$rawType, 'scalar'];
      }

      // @ Extract leading segment for protobuf innermost-head shadowing rule
      $dot = strpos($rawType, '.');
      $head = $dot === false ? $rawType : substr($rawType, 0, $dot);

      // @@ Walk enclosing scopes from innermost to global root in O(D)
      $prefix = $scope;
      while (true) {
         $candidateHead = $prefix !== '' ? "{$prefix}.{$head}" : $head;

         if (isSet($prefixes[$candidateHead])) {
            $candidateFull = $prefix !== '' ? "{$prefix}.{$rawType}" : $rawType;
            $kind = $visible[$candidateFull] ?? null;
            if ($kind === 'message' || $kind === 'enum') {
               return [$candidateFull, $kind];
            }

            throw new Fault(
               Kinds::UnresolvedType,
               "Unresolved protobuf type '{$rawType}' (shadowed by '{$candidateHead}' in scope '{$scope}').",
               $file,
               $line,
               $column,
            );
         }

         if ($prefix === '') {
            break;
         }

         $cut = strrpos($prefix, '.');
         $prefix = $cut === false ? '' : substr($prefix, 0, $cut);
      }

      throw new Fault(
         Kinds::UnresolvedType,
         "Unresolved protobuf type '{$rawType}' in scope '{$scope}'.",
         $file,
         $line,
         $column,
      );
   }

   /**
    * Sort and merge inclusive integer ranges into disjoint ascending intervals.
    *
    * @param list<array{0:int,1:int}> $ranges
    *
    * @return list<array{0:int,1:int}>
    */
   private static function merge (array $ranges): array
   {
      if (count($ranges) <= 1) {
         return $ranges;
      }

      usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

      /** @var list<array{0:int,1:int}> $merged */
      $merged = [$ranges[0]];
      $lastIdx = 0;

      $total = count($ranges);
      for ($i = 1; $i < $total; $i++) {
         $cur = $ranges[$i];
         $prevStart = $merged[$lastIdx][0];
         $prevEnd = $merged[$lastIdx][1];
         if ($cur[0] <= $prevEnd || $cur[0] - 1 <= $prevEnd) {
            if ($cur[1] > $prevEnd) {
               $merged[$lastIdx] = [$prevStart, $cur[1]];
            }
         }
         else {
            $merged[] = $cur;
            $lastIdx++;
         }
      }

      // :
      return $merged;
   }

   /**
    * Binary-search disjoint sorted intervals for `$number` in O(log R).
    *
    * @param list<array{0:int,1:int}> $merged
    *
    * @return null|array{0:int,1:int}
    */
   private static function hit (array $merged, int $number): null|array
   {
      $lo = 0;
      $hi = count($merged) - 1;

      // @@
      while ($lo <= $hi) {
         $mid = ($lo + $hi) >> 1;
         $range = $merged[$mid];
         if ($number < $range[0]) {
            $hi = $mid - 1;
         }
         else if ($number > $range[1]) {
            $lo = $mid + 1;
         }
         else {
            return $range;
         }
      }

      // :
      return null;
   }
}
