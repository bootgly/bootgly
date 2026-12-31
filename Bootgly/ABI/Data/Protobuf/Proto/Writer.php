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


use function array_filter;
use function array_values;
use function chr;
use function count;
use function explode;
use function implode;
use function ksort;
use function lcfirst;
use function ord;
use function preg_match;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strcasecmp;
use function strlen;
use function strrpos;
use function strtolower;
use function strtoupper;
use function substr;
use function trim;
use function ucfirst;
use function usort;
use function var_export;

use Bootgly\ABI\Data\Protobuf\Proto\AST\Document;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Enumeration;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Field;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Map;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Message;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Method;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Service;
use Bootgly\ABI\Data\Protobuf\Proto\Fault\Kinds;


/**
 * Deterministic pure-PHP code generator emitting user-owned, license-free
 * Bootgly Protobuf `Message` classes, int-backed `enum` definitions, server
 * `Service` descriptors, and typed multiplexed `RPC_Client_CLI` stubs.
 *
 * Every emitted file conforms strictly to `bootgly lint check` (all 8 rules,
 * zero exemptions) and cold PHPStan Level 9.
 *
 * @internal
 */
final class Writer
{
   /**
    * Acronyms normalized to Bootgly's `ABI\Syntax\Casing\Analyzer::ACRONYMS`
    * spelling so generated properties and parameters pass `bootgly lint check`.
    *
    * @var array<string,string>
    */
   private const array ACRONYMS = [
      'ABI' => 'ABI', 'ACI' => 'ACI', 'ACL' => 'ACL', 'ADI' => 'ADI', 'API' => 'API',
      'CLI' => 'CLI', 'CORS' => 'CORS', 'CPU' => 'CPU', 'CRLF' => 'CRLF', 'CSRF' => 'CSRF',
      'CSS' => 'CSS', 'CSV' => 'CSV', 'DNS' => 'DNS', 'EOL' => 'EOL', 'FTP' => 'FTP',
      'GUI' => 'GUI', 'HTML' => 'HTML', 'HTTP' => 'HTTP', 'HTTPS' => 'HTTPS', 'IO' => 'IO',
      'IP' => 'IP', 'JSON' => 'JSON', 'JWT' => 'JWT', 'MCP' => 'MCP', 'MIME' => 'MIME',
      'ORM' => 'ORM', 'PDF' => 'PDF', 'PEM' => 'PEM', 'PHP' => 'PHP', 'RAM' => 'RAM',
      'RPC' => 'RPC', 'SMTP' => 'SMTP', 'SQL' => 'SQL', 'SSE' => 'SSE', 'SSH' => 'SSH',
      'SSL' => 'SSL', 'TCP' => 'TCP', 'TLS' => 'TLS', 'TTL' => 'TTL', 'UDP' => 'UDP',
      'UI' => 'UI', 'URI' => 'URI', 'URL' => 'URL', 'UTF' => 'UTF', 'UUID' => 'UUID',
      'UX' => 'UX', 'WPI' => 'WPI', 'XML' => 'XML', 'YAML' => 'YAML',
   ];
   /**
    * PHP reserved keywords illegal as class, enum, or namespace segment names.
    *
    * @var array<string,true>
    */
   private const array KEYWORDS = [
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
   /**
    * PHP superglobal variable names forbidden as function parameter names.
    *
    * @var array<string,true>
    */
   private const array SUPERGLOBALS = [
      'GLOBALS' => true,
      '_SERVER' => true,
      '_GET' => true,
      '_POST' => true,
      '_FILES' => true,
      '_COOKIE' => true,
      '_SESSION' => true,
      '_REQUEST' => true,
      '_ENV' => true,
   ];
   /**
    * Proto3 scalar type → `Bootgly\ABI\Data\Protobuf\Field\Types` case name.
    *
    * @var array<string,string>
    */
   private const array TYPES = [
      'double' => 'Double',
      'float' => 'Float',
      'int64' => 'Int64',
      'uint64' => 'Uint64',
      'int32' => 'Int32',
      'fixed64' => 'Fixed64',
      'fixed32' => 'Fixed32',
      'bool' => 'Bool',
      'string' => 'String',
      'bytes' => 'Bytes',
      'uint32' => 'Uint32',
      'sfixed32' => 'Sfixed32',
      'sfixed64' => 'Sfixed64',
      'sint32' => 'Sint32',
      'sint64' => 'Sint64',
   ];
   /**
    * Proto3 scalar type → `[phpType, phpDocType, defaultLiteral]`.
    *
    * @var array<string,array{0:string,1:string,2:string}>
    */
   private const array SCALARS = [
      'double' => ['float', 'float', '0.0'],
      'float' => ['float', 'float', '0.0'],
      'int32' => ['int', 'int', '0'],
      'int64' => ['int', 'int', '0'],
      'uint32' => ['int', 'int', '0'],
      'uint64' => ['int|string', 'int|string', '0'],
      'sint32' => ['int', 'int', '0'],
      'sint64' => ['int', 'int', '0'],
      'fixed32' => ['int', 'int', '0'],
      'fixed64' => ['int|string', 'int|string', '0'],
      'sfixed32' => ['int', 'int', '0'],
      'sfixed64' => ['int', 'int', '0'],
      'bool' => ['bool', 'bool', 'false'],
      'string' => ['string', 'string', "''"],
      'bytes' => ['string', 'string', "''"],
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

   private const string FQ_FIELD = 'Bootgly\\ABI\\Data\\Protobuf\\Field';
   private const string FQ_TYPES = 'Bootgly\\ABI\\Data\\Protobuf\\Field\\Types';
   private const string FQ_MAP = 'Bootgly\\ABI\\Data\\Protobuf\\Map';
   private const string FQ_MESSAGE = 'Bootgly\\ABI\\Data\\Protobuf\\Message';
   private const string FQ_ONEOF = 'Bootgly\\ABI\\Data\\Protobuf\\OneOf';
   private const string FQ_CALLS = 'Bootgly\\API\\RPC\\GRPC\\Calls';
   private const string FQ_METADATA = 'Bootgly\\API\\RPC\\GRPC\\Metadata';
   private const string FQ_SERVICE = 'Bootgly\\API\\RPC\\GRPC\\Service';
   private const string FQ_CLIENT = 'Bootgly\\WPI\\Nodes\\RPC_Client_CLI';
   private const string FQ_REPLY = 'Bootgly\\WPI\\Nodes\\RPC_Client_CLI\\Reply';
   private const string FQ_STREAM = 'Bootgly\\WPI\\Nodes\\RPC_Client_CLI\\Stream';


   /**
    * Generate deterministic, license-free PHP source files for a resolved map
    * of `AST\Document`s.
    *
    * @param array<string,Document> $Documents Resolved documents (typically from `Proto::resolve()`).
    * @param null|string $namespace Optional PHP namespace override applied to generated classes.
    *
    * @return array<string,string> Deterministic map of safe relative `.php` paths → PHP source code.
    *
    * @throws Fault On unresolved symbols, invalid identifiers, or class/path/property collisions.
    */
   public static function generate (array $Documents, null|string $namespace = null): array
   {
      if ($namespace !== null) {
         self::validate($namespace, 'namespace');
      }

      // ! Pass 1: resolve PHP namespaces and index every proto symbol → PHP FQCN
      /** @var array<string,string> $docNamespaces */
      $docNamespaces = [];
      /** @var array<string,string> $symbolToPhp proto FQ symbol => PHP FQCN (no leading `\`) */
      $symbolToPhp = [];
      /** @var array<string,string> $enumDefaultCase proto FQ enum => PHP zero-case identifier */
      $enumDefaultCase = [];

      foreach ($Documents as $docKey => $Document) {
         $ns = self::qualify($Document, $namespace);
         $docNamespaces[$docKey] = $ns;

         foreach ($Document->Enums as $Enum) {
            $phpClass = self::name($Enum->name);
            $fqcn = $ns !== '' ? "{$ns}\\{$phpClass}" : $phpClass;
            $symbolToPhp[$Enum->fullName] = $fqcn;
            $enumDefaultCase[$Enum->fullName] = self::expand($Enum, $Document->name)[0]['case'];
         }

         foreach ($Document->Messages as $Message) {
            self::collect($Message, $ns, $Document->name, $symbolToPhp, $enumDefaultCase);
         }
      }

      // ! Pass 2: emit every enum, message (and nested), service descriptor, and typed client stub
      /** @var array<string,string> $files */
      $files = [];
      /** @var array<string,string> $seenLower lowercase relative path => original relative path */
      $seenLower = [];

      foreach ($Documents as $docKey => $Document) {
         $ns = $docNamespaces[$docKey];

         foreach ($Document->Enums as $Enum) {
            $fqcn = $symbolToPhp[$Enum->fullName];
            $relPath = str_replace('\\', '/', $fqcn) . '.php';
            self::guard(
               $files,
               $seenLower,
               $relPath,
               self::enumerate($Enum, $ns, $Document->name),
               $Document->name,
            );
         }

         foreach ($Document->Messages as $Message) {
            self::emit(
               $Message,
               $ns,
               $Document->name,
               $symbolToPhp,
               $enumDefaultCase,
               $files,
               $seenLower,
            );
         }

         foreach ($Document->Services as $Service) {
            $serviceClass = self::name($Service->name);
            $serviceFqcn = $ns !== '' ? "{$ns}\\{$serviceClass}" : $serviceClass;
            $servicePath = str_replace('\\', '/', $serviceFqcn) . '.php';

            // ! Hoist RPC constant-name derivation ONCE per service (O(M) instead of O(M^2))
            $seenConsts = ['NAME' => true];
            /** @var array<string,string> $constNames */
            $constNames = [];
            foreach ($Service->Methods as $Method) {
               $constNames[$Method->name] = self::capitalize($Method->name, $seenConsts);
            }

            self::guard(
               $files,
               $seenLower,
               $servicePath,
               self::describe($Service, $ns, $serviceClass, $Document->name, $symbolToPhp, $constNames),
               $Document->name,
            );

            $clientClass = "{$serviceClass}Client";
            $clientFqcn = $ns !== '' ? "{$ns}\\{$clientClass}" : $clientClass;
            $clientPath = str_replace('\\', '/', $clientFqcn) . '.php';
            $methodNs = $clientFqcn;

            self::guard(
               $files,
               $seenLower,
               $clientPath,
               self::compose($Service, $ns, $clientClass, $methodNs, $Document->name),
               $Document->name,
            );

            $seenMethodClasses = [];
            foreach ($Service->Methods as $Method) {
               $methodClass = self::name($Method->name);
               $lowerKey = strtolower($methodClass);
               if (isSet($seenMethodClasses[$lowerKey])) {
                  throw new Fault(
                     Kinds::InvalidCodegen,
                     "RPC method '{$Method->name}' in '{$Service->fullName}' collides with generated class '{$methodClass}'.",
                     $Document->name,
                     $Method->line,
                     $Method->column,
                  );
               }
               $seenMethodClasses[$lowerKey] = true;

               $methodFqcn = "{$methodNs}\\{$methodClass}";
               $methodPath = str_replace('\\', '/', $methodFqcn) . '.php';

               self::guard(
                  $files,
                  $seenLower,
                  $methodPath,
                  self::handle(
                     $Service,
                     $Method,
                     $methodNs,
                     $methodClass,
                     $serviceFqcn,
                     $constNames[$Method->name],
                     $Document->name,
                     $symbolToPhp,
                  ),
                  $Document->name,
               );
            }
         }
      }

      ksort($files);

      // :
      return $files;
   }

   /**
    * Recursively index a `Message` and all nested enums/messages into `$symbolToPhp`.
    *
    * @param array<string,string> $symbolToPhp
    * @param array<string,string> $enumDefaultCase
    */
   private static function collect (
      Message $Message,
      string $ns,
      string $source,
      array &$symbolToPhp,
      array &$enumDefaultCase,
   ): void
   {
      $phpClass = self::name($Message->name);
      $fqcn = $ns !== '' ? "{$ns}\\{$phpClass}" : $phpClass;
      $symbolToPhp[$Message->fullName] = $fqcn;

      $nestedNs = $fqcn;
      foreach ($Message->Enums as $Enum) {
         $enumClass = self::name($Enum->name);
         $enumFqcn = "{$nestedNs}\\{$enumClass}";
         $symbolToPhp[$Enum->fullName] = $enumFqcn;
         $enumDefaultCase[$Enum->fullName] = self::expand($Enum, $source)[0]['case'];
      }

      foreach ($Message->Messages as $Nested) {
         self::collect($Nested, $nestedNs, $source, $symbolToPhp, $enumDefaultCase);
      }
   }

   /**
    * Recursively emit a `Message` and all nested enums/messages.
    *
    * @param array<string,string> $symbolToPhp
    * @param array<string,string> $enumDefaultCase
    * @param array<string,string> $files
    * @param array<string,string> $seenLower
    */
   private static function emit (
      Message $Message,
      string $ns,
      string $source,
      array $symbolToPhp,
      array $enumDefaultCase,
      array &$files,
      array &$seenLower,
   ): void
   {
      $fqcn = $symbolToPhp[$Message->fullName];
      $relPath = str_replace('\\', '/', $fqcn) . '.php';
      self::guard(
         $files,
         $seenLower,
         $relPath,
         self::render($Message, $ns, $fqcn, $source, $symbolToPhp, $enumDefaultCase),
         $source,
      );

      $nestedNs = $fqcn;
      foreach ($Message->Enums as $Enum) {
         $enumFqcn = $symbolToPhp[$Enum->fullName];
         $enumPath = str_replace('\\', '/', $enumFqcn) . '.php';
         self::guard(
            $files,
            $seenLower,
            $enumPath,
            self::enumerate($Enum, $nestedNs, $source),
            $source,
         );
      }

      foreach ($Message->Messages as $Nested) {
         self::emit(
            $Nested,
            $nestedNs,
            $source,
            $symbolToPhp,
            $enumDefaultCase,
            $files,
            $seenLower,
         );
      }
   }

   /**
    * Render a single int-backed PHP `enum` file for a proto3 `Enumeration`.
    */
   private static function enumerate (Enumeration $Enum, string $ns, string $source): string
   {
      $enumClass = self::name($Enum->name);
      $entries = self::expand($Enum, $source);
      $safeSource = self::comment($source);
      $safeFullName = self::comment($Enum->fullName);

      $lines = [
         '<?php',
         '',
         '// Generated by Bootgly Protobuf compiler. DO NOT EDIT.',
         "// source: {$safeSource}",
         '',
      ];

      if ($ns !== '') {
         $lines[] = "namespace {$ns};";
         $lines[] = '';
         $lines[] = '';
      }

      $lines[] = '/**';
      $lines[] = " * Generated proto3 enum `{$safeFullName}`.";
      $lines[] = ' */';
      $lines[] = "enum {$enumClass}: int";
      $lines[] = '{';

      $aliases = [];
      foreach ($entries as $entry) {
         if ($entry['aliasOf'] === null) {
            $lines[] = "   case {$entry['case']} = {$entry['number']};";
         }
         else {
            $aliases[] = $entry;
         }
      }

      if ($aliases !== []) {
         $lines[] = '';
         foreach ($aliases as $alias) {
            $lines[] = "   public const self {$alias['case']} = self::{$alias['aliasOf']};";
         }
      }

      $lines[] = '}';
      $lines[] = '';

      // :
      return implode("\n", $lines);
   }

   /**
    * Render a single concrete `Message` PHP file.
    *
    * @param array<string,string> $symbolToPhp
    * @param array<string,string> $enumDefaultCase
    */
   private static function render (
      Message $Message,
      string $ns,
      string $fqcn,
      string $source,
      array $symbolToPhp,
      array $enumDefaultCase,
   ): string
   {
      $className = self::shorten($fqcn);
      /** @var array{used:array<string,string>,aliases:array<string,string>} $imports */
      $imports = [
         'used' => [],
         'aliases' => [strtolower($className) => $fqcn],
      ];

      $baseMessage = self::alias($imports, self::FQ_MESSAGE, $ns, 'ProtobufMessage');

      // ! Gather all fields, maps, and oneof members in source order
      $hasFields = $Message->Fields !== [] || $Message->OneOfs !== [];
      $hasMaps = $Message->Maps !== [];
      $hasOneOfs = $Message->OneOfs !== [];

      $attrField = $hasFields ? self::alias($imports, self::FQ_FIELD, $ns, 'ProtobufField') : '';
      $attrTypes = ($hasFields || $hasMaps) ? self::alias($imports, self::FQ_TYPES, $ns, 'ProtobufTypes') : '';
      $attrMap = $hasMaps ? self::alias($imports, self::FQ_MAP, $ns, 'ProtobufMap') : '';
      $attrOneOf = $hasOneOfs ? self::alias($imports, self::FQ_ONEOF, $ns, 'ProtobufOneOf') : '';

      /** @var array<string,true> $seenProps */
      $seenProps = [];
      /** @var list<string> $members */
      $members = [];

      // # Regular & repeated fields
      foreach ($Message->Fields as $Field) {
         if ($Field->oneof !== null) {
            throw new Fault(
               Kinds::InvalidCodegen,
               "Field '{$Field->name}' on '{$Message->fullName}' declares oneof '{$Field->oneof}' outside Message::\$OneOfs.",
               $source,
               $Field->line,
               $Field->column,
            );
         }
         $members[] = self::declare(
            $Field,
            $Message->fullName,
            $ns,
            $fqcn,
            $source,
            $attrField,
            $attrTypes,
            $attrOneOf,
            $imports,
            $symbolToPhp,
            $enumDefaultCase,
            $seenProps,
         );
      }

      // # Map fields
      foreach ($Message->Maps as $Map) {
         $members[] = self::map(
            $Map,
            $Message->fullName,
            $ns,
            $fqcn,
            $source,
            $attrMap,
            $attrTypes,
            $imports,
            $symbolToPhp,
            $seenProps,
         );
      }

      // # Oneof member fields
      foreach ($Message->OneOfs as $OneOf) {
         foreach ($OneOf->Fields as $Field) {
            $members[] = self::declare(
               $Field,
               $Message->fullName,
               $ns,
               $fqcn,
               $source,
               $attrField,
               $attrTypes,
               $attrOneOf,
               $imports,
               $symbolToPhp,
               $enumDefaultCase,
               $seenProps,
            );
         }
      }

      $safeSource = self::comment($source);
      $safeFullName = self::comment($Message->fullName);

      $lines = [
         '<?php',
         '',
         '// Generated by Bootgly Protobuf compiler. DO NOT EDIT.',
         "// source: {$safeSource}",
         '',
      ];

      if ($ns !== '') {
         $lines[] = "namespace {$ns};";
         $lines[] = '';
         $lines[] = '';
      }

      $importBlock = self::format($imports['used']);
      if ($importBlock !== '') {
         $lines[] = $importBlock;
         $lines[] = '';
         $lines[] = '';
      }

      $lines[] = '/**';
      $lines[] = " * Generated proto3 message `{$safeFullName}`.";
      $lines[] = ' */';
      $lines[] = "final class {$className} extends {$baseMessage}";
      $lines[] = '{';

      if ($members !== []) {
         $lines[] = '   // * Data';
         $lines[] = implode("\n\n", $members);
      }

      $lines[] = '}';
      $lines[] = '';

      // :
      return implode("\n", $lines);
   }

   /**
    * Render a single `#[Field]` (and optional `#[OneOf]`) property block.
    *
    * @param array{used:array<string,string>,aliases:array<string,string>} $imports
    * @param array<string,string> $symbolToPhp
    * @param array<string,string> $enumDefaultCase
    * @param array<string,true> $seenProps
    */
   private static function declare (
      Field $Field,
      string $messageFullName,
      string $ns,
      string $selfFqcn,
      string $source,
      string $attrField,
      string $attrTypes,
      string $attrOneOf,
      array &$imports,
      array $symbolToPhp,
      array $enumDefaultCase,
      array &$seenProps,
   ): string
   {
      if ($Field->resolvedKind === '' || $Field->resolvedType === '') {
         throw new Fault(
            Kinds::UnresolvedType,
            "Field '{$Field->name}' on '{$messageFullName}' has not been resolved.",
            $source,
            $Field->line,
            $Field->column,
         );
      }

      $isMessage = $Field->resolvedKind === 'message';
      $isEnum = $Field->resolvedKind === 'enum';
      $prop = self::derive($Field->name, isObject: $isMessage, source: $source, line: $Field->line, column: $Field->column);
      self::claim($seenProps, $prop, $Field->name, $messageFullName, $source, $Field->line, $Field->column);

      $typeCase = match ($Field->resolvedKind) {
         'message' => 'Message',
         'enum' => 'Enum',
         default => self::TYPES[$Field->resolvedType] ?? throw new Fault(
            Kinds::InvalidCodegen,
            "Unknown proto3 scalar type '{$Field->resolvedType}'.",
            $source,
            $Field->line,
            $Field->column,
         ),
      };

      $targetRef = null;
      if ($isMessage || $isEnum) {
         $targetFqcn = $symbolToPhp[$Field->resolvedType] ?? null;
         if ($targetFqcn === null) {
            throw new Fault(
               Kinds::UnresolvedType,
               "Unresolved generated PHP class for symbol '{$Field->resolvedType}'.",
               $source,
               $Field->line,
               $Field->column,
            );
         }
         $targetRef = $targetFqcn === $selfFqcn
            ? 'self'
            : self::alias($imports, $targetFqcn, $ns);
      }

      // @ Build #[Field(...)] arguments cleanly
      $args = [(string) $Field->number, "{$attrTypes}::{$typeCase}"];
      if ($Field->repeated) {
         $args[] = 'repeated: true';
      }
      if ($Field->optional) {
         $args[] = 'optional: true';
      }
      if ($targetRef !== null) {
         $args[] = "class: {$targetRef}::class";
      }
      if (
         $Field->repeated
         && $Field->packed === false
         && $isMessage === false
         && isSet(self::UNPACKABLE[$Field->resolvedType]) === false
      ) {
         $args[] = 'packed: false';
      }

      $block = [];
      $docLines = [];
      if ($Field->deprecated) {
         $docLines[] = '@deprecated';
      }

      if ($Field->repeated) {
         $elemDoc = match ($Field->resolvedKind) {
            'message' => (string) $targetRef,
            'enum' => "int|{$targetRef}",
            default => self::SCALARS[$Field->resolvedType][1],
         };
         $docLines[] = "@var array<int,{$elemDoc}>";
         $phpType = 'array';
         $default = '[]';
      }
      else if ($isMessage) {
         $phpType = "null|{$targetRef}";
         $default = 'null';
      }
      else if ($isEnum) {
         if ($Field->optional || $Field->oneof !== null) {
            $phpType = "null|int|{$targetRef}";
            $default = 'null';
         }
         else {
            $zeroCase = $enumDefaultCase[$Field->resolvedType];
            $phpType = "int|{$targetRef}";
            $default = "{$targetRef}::{$zeroCase}";
         }
      }
      else {
         [$scalarType, , $scalarDefault] = self::SCALARS[$Field->resolvedType];
         if ($Field->optional || $Field->oneof !== null) {
            $phpType = "null|{$scalarType}";
            $default = 'null';
         }
         else {
            $phpType = $scalarType;
            $default = $scalarDefault;
         }
      }

      if ($docLines !== []) {
         if (count($docLines) === 1) {
            $block[] = "   /** {$docLines[0]} */";
         }
         else {
            $block[] = '   /**';
            foreach ($docLines as $dl) {
               $block[] = "    * {$dl}";
            }
            $block[] = '    */';
         }
      }

      $block[] = "   #[{$attrField}(" . implode(', ', $args) . ')]';
      if ($Field->oneof !== null) {
         $groupLiteral = var_export($Field->oneof, true);
         $block[] = "   #[{$attrOneOf}({$groupLiteral})]";
      }
      $block[] = "   public {$phpType} \${$prop} = {$default};";

      // :
      return implode("\n", $block);
   }

   /**
    * Render a single `#[Map]` property block.
    *
    * @param array{used:array<string,string>,aliases:array<string,string>} $imports
    * @param array<string,string> $symbolToPhp
    * @param array<string,true> $seenProps
    */
   private static function map (
      Map $Map,
      string $messageFullName,
      string $ns,
      string $selfFqcn,
      string $source,
      string $attrMap,
      string $attrTypes,
      array &$imports,
      array $symbolToPhp,
      array &$seenProps,
   ): string
   {
      if ($Map->resolvedValueKind === '' || $Map->resolvedValueType === '') {
         throw new Fault(
            Kinds::UnresolvedType,
            "Map field '{$Map->name}' on '{$messageFullName}' has not been resolved.",
            $source,
            $Map->line,
            $Map->column,
         );
      }

      $isMessage = $Map->resolvedValueKind === 'message';
      $isEnum = $Map->resolvedValueKind === 'enum';
      $prop = self::derive($Map->name, isObject: $isMessage, source: $source, line: $Map->line, column: $Map->column);
      self::claim($seenProps, $prop, $Map->name, $messageFullName, $source, $Map->line, $Map->column);

      $keyCase = self::TYPES[$Map->keyType] ?? throw new Fault(
         Kinds::InvalidField,
         "Invalid map key type '{$Map->keyType}' on '{$messageFullName}.{$Map->name}'.",
         $source,
         $Map->line,
         $Map->column,
      );
      $valCase = match ($Map->resolvedValueKind) {
         'message' => 'Message',
         'enum' => 'Enum',
         default => self::TYPES[$Map->resolvedValueType] ?? throw new Fault(
            Kinds::InvalidCodegen,
            "Unknown proto3 map value type '{$Map->resolvedValueType}'.",
            $source,
            $Map->line,
            $Map->column,
         ),
      };

      $targetRef = null;
      if ($isMessage || $isEnum) {
         $targetFqcn = $symbolToPhp[$Map->resolvedValueType] ?? null;
         if ($targetFqcn === null) {
            throw new Fault(
               Kinds::UnresolvedType,
               "Unresolved generated PHP class for map value symbol '{$Map->resolvedValueType}'.",
               $source,
               $Map->line,
               $Map->column,
            );
         }
         $targetRef = $targetFqcn === $selfFqcn
            ? 'self'
            : self::alias($imports, $targetFqcn, $ns);
      }

      $keyDoc = match ($Map->keyType) {
         'string', 'uint64', 'fixed64' => 'int|string',
         default => 'int',
      };
      $valDoc = match ($Map->resolvedValueKind) {
         'message' => (string) $targetRef,
         'enum' => "int|{$targetRef}",
         default => self::SCALARS[$Map->resolvedValueType][1],
      };

      $args = [(string) $Map->number, "{$attrTypes}::{$keyCase}", "{$attrTypes}::{$valCase}"];
      if ($targetRef !== null) {
         $args[] = "class: {$targetRef}::class";
      }

      $block = [];
      if ($Map->deprecated) {
         $block[] = '   /**';
         $block[] = '    * @deprecated';
         $block[] = "    * @var array<{$keyDoc},{$valDoc}>";
         $block[] = '    */';
      }
      else {
         $block[] = "   /** @var array<{$keyDoc},{$valDoc}> */";
      }

      $block[] = "   #[{$attrMap}(" . implode(', ', $args) . ')]';
      $block[] = "   public array \${$prop} = [];";

      // :
      return implode("\n", $block);
   }

   /**
    * Render a server `Service` descriptor class (`<Service>.php`).
    *
    * @param array<string,string> $symbolToPhp
    * @param array<string,string> $constNames
    */
   private static function describe (
      Service $Service,
      string $ns,
      string $serviceClass,
      string $source,
      array $symbolToPhp,
      array $constNames,
   ): string
   {
      $fqcn = $ns !== '' ? "{$ns}\\{$serviceClass}" : $serviceClass;
      /** @var array{used:array<string,string>,aliases:array<string,string>} $imports */
      $imports = [
         'used' => [],
         'aliases' => [strtolower($serviceClass) => $fqcn],
      ];

      $grpcService = self::alias($imports, self::FQ_SERVICE, $ns, 'GRPCService');
      $grpcCalls = $Service->Methods !== [] ? self::alias($imports, self::FQ_CALLS, $ns, 'GRPCCalls') : '';
      $closureRef = $Service->Methods !== [] ? self::alias($imports, 'Closure', $ns, 'PHPClosure') : '';

      // ! Collect all derived RPC parameter names upfront and pick a collision-free local descriptor var
      /** @var array<string,string> $methodParams methodName => derived PHP param name */
      $methodParams = [];
      /** @var array<string,true> $seenParams */
      $seenParams = [];
      foreach ($Service->Methods as $Method) {
         $paramName = self::derive($Method->name, isObject: true, source: $source, line: $Method->line, column: $Method->column);
         if (isSet($seenParams[$paramName])) {
            throw new Fault(
               Kinds::InvalidCodegen,
               "RPC '{$Method->name}' parameter '\${$paramName}' collides in '{$Service->fullName}::serve()'.",
               $source,
               $Method->line,
               $Method->column,
            );
         }
         $seenParams[$paramName] = true;
         $methodParams[$Method->name] = $paramName;
      }

      $descriptorVar = 'Descriptor';
      if (isSet($seenParams[$descriptorVar])) {
         $descriptorVar = 'Registry';
      }
      if (isSet($seenParams[$descriptorVar])) {
         $descriptorVar = 'ServiceDescriptor';
      }
      $varSuffix = 2;
      while (isSet($seenParams[$descriptorVar])) {
         $descriptorVar = "Descriptor{$varSuffix}";
         $varSuffix++;
      }

      $consts = [
         '   /** Fully-qualified protobuf service name. */',
         '   public const string NAME = ' . var_export($Service->fullName, true) . ';',
      ];
      $params = [];
      $paramDocs = [];
      $binds = [];

      foreach ($Service->Methods as $Method) {
         if ($Method->resolvedRequest === '' || $Method->resolvedResponse === '') {
            throw new Fault(
               Kinds::UnresolvedType,
               "RPC '{$Service->fullName}.{$Method->name}' has unresolved request/response types.",
               $source,
               $Method->line,
               $Method->column,
            );
         }

         $constName = $constNames[$Method->name];
         $fullPath = "/{$Service->fullName}/{$Method->name}";
         $safeMethod = self::comment($Method->name);
         $consts[] = "   /** Full gRPC method path for `{$safeMethod}`. */";
         $consts[] = "   public const string {$constName} = " . var_export($fullPath, true) . ';';

         $paramName = $methodParams[$Method->name];

         $reqFqcn = $symbolToPhp[$Method->resolvedRequest] ?? throw new Fault(
            Kinds::UnresolvedType,
            "Unresolved PHP request class for '{$Method->resolvedRequest}'.",
            $source,
            $Method->line,
            $Method->column,
         );
         $resFqcn = $symbolToPhp[$Method->resolvedResponse] ?? throw new Fault(
            Kinds::UnresolvedType,
            "Unresolved PHP response class for '{$Method->resolvedResponse}'.",
            $source,
            $Method->line,
            $Method->column,
         );

         $reqRef = self::alias($imports, $reqFqcn, $ns);
         $resRef = self::alias($imports, $resFqcn, $ns);

         $callCase = match (true) {
            $Method->clientStreaming && $Method->serverStreaming => 'BidiStream',
            $Method->clientStreaming => 'ClientStream',
            $Method->serverStreaming => 'ServerStream',
            default => 'Unary',
         };

         $params[] = "      null|{$closureRef} \${$paramName} = null,";
         $paramDocs[] = "    * @param null|{$closureRef} \${$paramName} {$callCase} handler for `" . self::comment($fullPath) . '`.';

         $methodLiteral = var_export($Method->name, true);
         $binds[] = <<<PHP
      if (\${$paramName} !== null) {
         \${$descriptorVar}->bind(
            name: {$methodLiteral},
            Call: {$grpcCalls}::{$callCase},
            request: {$reqRef}::class,
            response: {$resRef}::class,
            Handler: \${$paramName},
         );
      }
PHP;
      }

      $safeSource = self::comment($source);
      $safeFullName = self::comment($Service->fullName);

      $lines = [
         '<?php',
         '',
         '// Generated by Bootgly Protobuf compiler. DO NOT EDIT.',
         "// source: {$safeSource}",
         '',
      ];

      if ($ns !== '') {
         $lines[] = "namespace {$ns};";
         $lines[] = '';
         $lines[] = '';
      }

      $importBlock = self::format($imports['used']);
      if ($importBlock !== '') {
         $lines[] = $importBlock;
         $lines[] = '';
         $lines[] = '';
      }

      $lines[] = '/**';
      $lines[] = " * Generated gRPC service descriptor for `{$safeFullName}`.";
      $lines[] = ' */';
      $lines[] = "final class {$serviceClass}";
      $lines[] = '{';
      $lines[] = implode("\n", $consts);
      $lines[] = '';
      $lines[] = '';
      $lines[] = '   /**';
      $lines[] = '    * Build a `Bootgly\API\RPC\GRPC\Service` descriptor with bound RPC handlers.';
      if ($paramDocs !== []) {
         $lines[] = '    *';
         foreach ($paramDocs as $pd) {
            $lines[] = $pd;
         }
      }
      $lines[] = '    *';
      $lines[] = "    * @return {$grpcService}";
      $lines[] = '    */';

      if ($params !== []) {
         $lines[] = '   public static function serve (';
         foreach ($params as $p) {
            $lines[] = $p;
         }
         $lines[] = "   ): {$grpcService}";
      }
      else {
         $lines[] = "   public static function serve (): {$grpcService}";
      }

      $lines[] = '   {';
      $lines[] = '      // !';
      $lines[] = "      \${$descriptorVar} = new {$grpcService}(self::NAME);";

      if ($binds !== []) {
         $lines[] = '';
         $lines[] = '      // @';
         $lines[] = implode("\n", $binds);
      }

      $lines[] = '';
      $lines[] = '      // :';
      $lines[] = "      return \${$descriptorVar};";
      $lines[] = '   }';
      $lines[] = '}';
      $lines[] = '';

      // :
      return implode("\n", $lines);
   }

   /**
    * Render a typed multiplexed client facade (`<Service>Client.php`) with lazy
    * PHP 8.5 asymmetric-visibility backed property hooks for each RPC handle.
    */
   private static function compose (
      Service $Service,
      string $ns,
      string $clientClass,
      string $methodNs,
      string $source,
   ): string
   {
      $fqcn = $ns !== '' ? "{$ns}\\{$clientClass}" : $clientClass;
      /** @var array{used:array<string,string>,aliases:array<string,string>} $imports */
      $imports = [
         'used' => [],
         'aliases' => [strtolower($clientClass) => $fqcn],
      ];

      $rpcClient = self::alias($imports, self::FQ_CLIENT, $ns, 'RPCClient');

      $seenProps = ['Client' => true];
      $hooks = [];

      foreach ($Service->Methods as $Method) {
         $methodClass = self::name($Method->name);
         $methodFqcn = "{$methodNs}\\{$methodClass}";
         $methodRef = self::alias($imports, $methodFqcn, $ns);

         $prop = self::derive($Method->name, isObject: true, source: $source, line: $Method->line, column: $Method->column);
         if (isSet($seenProps[$prop])) {
            throw new Fault(
               Kinds::InvalidCodegen,
               "RPC '{$Method->name}' property '\${$prop}' collides on '{$clientClass}'.",
               $source,
               $Method->line,
               $Method->column,
            );
         }
         $seenProps[$prop] = true;

         $fullPath = self::comment("/{$Service->fullName}/{$Method->name}");
         $hooks[] = <<<PHP
   /** Lazy RPC handle for `{$fullPath}`. */
   public private(set) {$methodRef} \${$prop} {
      get => \$this->{$prop} ??= new {$methodRef}(\$this->Client);
   }
PHP;
      }

      $safeSource = self::comment($source);
      $safeFullName = self::comment($Service->fullName);

      $lines = [
         '<?php',
         '',
         '// Generated by Bootgly Protobuf compiler. DO NOT EDIT.',
         "// source: {$safeSource}",
         '',
      ];

      if ($ns !== '') {
         $lines[] = "namespace {$ns};";
         $lines[] = '';
         $lines[] = '';
      }

      $importBlock = self::format($imports['used']);
      if ($importBlock !== '') {
         $lines[] = $importBlock;
         $lines[] = '';
         $lines[] = '';
      }

      $lines[] = '/**';
      $lines[] = " * Generated typed gRPC client for `{$safeFullName}`.";
      $lines[] = ' */';
      $lines[] = "final class {$clientClass}";
      $lines[] = '{';
      $lines[] = '   // * Config';
      $lines[] = '   /** Underlying multiplexed gRPC over HTTP/2 client node. */';
      $lines[] = "   public private(set) {$rpcClient} \$Client;";

      if ($hooks !== []) {
         $lines[] = '';
         $lines[] = '   // * Metadata';
         $lines[] = implode("\n", $hooks);
      }

      $lines[] = '';
      $lines[] = '';
      $lines[] = '   /**';
      $lines[] = "    * @param {$rpcClient} \$Client Underlying gRPC client node.";
      $lines[] = '    */';
      $lines[] = "   public function __construct ({$rpcClient} \$Client)";
      $lines[] = '   {';
      $lines[] = '      // * Config';
      $lines[] = '      $this->Client = $Client;';
      $lines[] = '   }';
      $lines[] = '';
      $lines[] = '   /**';
      $lines[] = '    * Close the underlying gRPC client and cancel all active streams.';
      $lines[] = '    *';
      $lines[] = '    * @return void';
      $lines[] = '    */';
      $lines[] = '   public function close (): void';
      $lines[] = '   {';
      $lines[] = '      // @';
      $lines[] = '      $this->Client->close();';
      $lines[] = '   }';
      $lines[] = '}';
      $lines[] = '';

      // :
      return implode("\n", $lines);
   }

   /**
    * Render a single typed RPC method handle (`<Service>Client/<Method>.php`).
    *
    * @param array<string,string> $symbolToPhp
    */
   private static function handle (
      Service $Service,
      Method $Method,
      string $methodNs,
      string $methodClass,
      string $serviceFqcn,
      string $constName,
      string $source,
      array $symbolToPhp,
   ): string
   {
      $fqcn = "{$methodNs}\\{$methodClass}";
      /** @var array{used:array<string,string>,aliases:array<string,string>} $imports */
      $imports = [
         'used' => [],
         'aliases' => [strtolower($methodClass) => $fqcn],
      ];

      $sensitiveRef = self::alias($imports, 'SensitiveParameter', $methodNs, 'PHPSensitiveParameter');

      $rpcClient = self::alias($imports, self::FQ_CLIENT, $methodNs, 'RPCClient');
      $grpcMetadata = self::alias($imports, self::FQ_METADATA, $methodNs, 'GRPCMetadata');
      $rpcStream = self::alias($imports, self::FQ_STREAM, $methodNs, 'RPCStream');
      $isUnary = $Method->clientStreaming === false && $Method->serverStreaming === false;
      $rpcReply = $isUnary ? self::alias($imports, self::FQ_REPLY, $methodNs, 'RPCReply') : '';
      $serviceRef = self::alias($imports, $serviceFqcn, $methodNs, 'ServiceDescriptor');

      $resFqcn = $symbolToPhp[$Method->resolvedResponse] ?? throw new Fault(
         Kinds::UnresolvedType,
         "Unresolved PHP response class for '{$Method->resolvedResponse}'.",
         $source,
         $Method->line,
         $Method->column,
      );
      $resRef = self::alias($imports, $resFqcn, $methodNs);

      $reqRef = '';
      if ($Method->clientStreaming === false) {
         $reqFqcn = $symbolToPhp[$Method->resolvedRequest] ?? throw new Fault(
            Kinds::UnresolvedType,
            "Unresolved PHP request class for '{$Method->resolvedRequest}'.",
            $source,
            $Method->line,
            $Method->column,
         );
         $reqRef = self::alias($imports, $reqFqcn, $methodNs);
      }

      $safeSource = self::comment($source);
      $fullPath = self::comment("/{$Service->fullName}/{$Method->name}");
      $kindLabel = match (true) {
         $Method->clientStreaming && $Method->serverStreaming => 'bidirectional-streaming',
         $Method->clientStreaming => 'client-streaming',
         $Method->serverStreaming => 'server-streaming',
         default => 'unary',
      };

      $lines = [
         '<?php',
         '',
         '// Generated by Bootgly Protobuf compiler. DO NOT EDIT.',
         "// source: {$safeSource}",
         '',
         "namespace {$methodNs};",
         '',
         '',
         self::format($imports['used']),
         '',
         '',
         '/**',
         " * Generated {$kindLabel} RPC handle for `{$fullPath}`.",
         ' */',
         "final class {$methodClass}",
         '{',
         '   // * Config',
         '   /** Underlying gRPC client node. */',
         "   public private(set) {$rpcClient} \$Client;",
         '',
         '',
         '   /**',
         "    * @param {$rpcClient} \$Client Underlying gRPC client node.",
         '    */',
         "   public function __construct ({$rpcClient} \$Client)",
         '   {',
      ];

      $lines[] = '      // * Config';
      $lines[] = '      $this->Client = $Client;';
      $lines[] = '   }';

      // # Unary `call()`
      if ($isUnary) {
         $lines[] = '';
         $lines[] = '   /**';
         $lines[] = "    * Execute unary RPC `{$fullPath}`.";
         $lines[] = '    *';
         $lines[] = "    * @param {$reqRef} \$Request Protobuf request message.";
         $lines[] = "    * @param null|{$grpcMetadata} \$Metadata Optional outbound request metadata.";
         $lines[] = '    * @param null|int|float $timeout Optional per-call timeout in seconds.';
         $lines[] = '    * @param null|bool $compress Optional per-call gzip opt-in.';
         $lines[] = '    *';
         $lines[] = "    * @return {$rpcReply}<{$resRef}>";
         $lines[] = '    */';
         $lines[] = '   public function call (';
         $lines[] = "      #[{$sensitiveRef}] {$reqRef} \$Request,";
         $lines[] = "      #[{$sensitiveRef}] null|{$grpcMetadata} \$Metadata = null,";
         $lines[] = '      null|int|float $timeout = null,';
         $lines[] = '      null|bool $compress = null,';
         $lines[] = "   ): {$rpcReply}";
         $lines[] = '   {';
         $lines[] = '      // :';
         $lines[] = '      return $this->Client->call(';
         $lines[] = "         {$serviceRef}::{$constName},";
         $lines[] = '         $Request,';
         $lines[] = "         {$resRef}::class,";
         $lines[] = '         $Metadata,';
         $lines[] = '         $timeout,';
         $lines[] = '         $compress,';
         $lines[] = '      );';
         $lines[] = '   }';
      }

      // # Multiplexed `open()` (Unary, ServerStream, ClientStream, BidiStream)
      $lines[] = '';
      $lines[] = '   /**';
      $lines[] = "    * Open a multiplexed stream for {$kindLabel} RPC `{$fullPath}`.";
      $lines[] = '    *';
      if ($Method->clientStreaming === false) {
         $lines[] = "    * @param {$reqRef} \$Request Protobuf request message.";
      }
      $lines[] = "    * @param null|{$grpcMetadata} \$Metadata Optional outbound request metadata.";
      $lines[] = '    * @param null|int|float $timeout Optional per-call timeout in seconds.';
      $lines[] = '    * @param null|bool $compress Optional per-call gzip opt-in.';
      $lines[] = '    *';
      $lines[] = "    * @return {$rpcStream}<{$resRef}>";
      $lines[] = '    */';
      $lines[] = '   public function open (';
      if ($Method->clientStreaming === false) {
         $lines[] = "      #[{$sensitiveRef}] {$reqRef} \$Request,";
      }
      $lines[] = "      #[{$sensitiveRef}] null|{$grpcMetadata} \$Metadata = null,";
      $lines[] = '      null|int|float $timeout = null,';
      $lines[] = '      null|bool $compress = null,';
      $lines[] = "   ): {$rpcStream}";
      $lines[] = '   {';
      $lines[] = '      // :';
      $lines[] = '      return $this->Client->open(';
      $lines[] = "         {$serviceRef}::{$constName},";
      $lines[] = "         {$resRef}::class,";
      $lines[] = $Method->clientStreaming === false ? '         $Request,' : '         null,';
      $lines[] = '         $Metadata,';
      $lines[] = '         $timeout,';
      $lines[] = '         $compress,';
      $lines[] = '      );';
      $lines[] = '   }';
      $lines[] = '}';
      $lines[] = '';

      // :
      return implode("\n", $lines);
   }

   /**
    * Resolve the target PHP namespace for a `Document` (`--namespace` override
    * > `option php_namespace` > PascalCase `package` > `''`).
    */
   private static function qualify (Document $Document, null|string $override): string
   {
      if ($override !== null) {
         return $override;
      }
      if ($Document->phpNamespace !== null) {
         self::validate($Document->phpNamespace, $Document->name);

         return $Document->phpNamespace;
      }
      if ($Document->package === '') {
         return '';
      }

      $segments = [];
      foreach (explode('.', $Document->package) as $part) {
         $segments[] = self::name($part);
      }

      // :
      return implode('\\', $segments);
   }

   /**
    * Validate an explicit PHP namespace (`--namespace` or `option php_namespace`),
    * forbidding syntax errors, injection characters, or PHP reserved keyword segments.
    */
   private static function validate (string $namespace, string $source): void
   {
      if ($namespace === '') {
         throw new Fault(
            Kinds::InvalidIdentifier,
            'Target PHP namespace override cannot be empty.',
            $source,
         );
      }
      if ($namespace[0] === '\\' || $namespace[strlen($namespace) - 1] === '\\') {
         throw new Fault(
            Kinds::InvalidIdentifier,
            "Invalid PHP namespace '{$namespace}': must not start or end with backslash.",
            $source,
         );
      }

      foreach (explode('\\', $namespace) as $segment) {
         if ($segment === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $segment) !== 1) {
            throw new Fault(
               Kinds::InvalidIdentifier,
               "Invalid PHP namespace segment '{$segment}' in '{$namespace}'.",
               $source,
            );
         }
         if (isSet(self::KEYWORDS[strtolower($segment)])) {
            throw new Fault(
               Kinds::InvalidIdentifier,
               "PHP namespace segment '{$segment}' in '{$namespace}' is a reserved PHP keyword.",
               $source,
            );
         }
      }
   }

   /**
    * Convert a proto identifier or package segment to a safe PascalCase PHP
    * class/enum/namespace identifier, prefixing leading digits and PHP reserved
    * keywords with `PB` and validating the final result against PHP syntax.
    */
   private static function name (string $raw): string
   {
      $parts = array_values(array_filter(explode('_', $raw), static fn (string $s): bool => $s !== ''));
      if ($parts === []) {
         throw new Fault(
            Kinds::InvalidIdentifier,
            "Cannot derive a valid PHP class identifier from '{$raw}'.",
         );
      }

      $out = '';
      foreach ($parts as $part) {
         $out .= ucfirst($part);
      }

      if ($out[0] >= '0' && $out[0] <= '9') {
         $out = "PB{$out}";
      }
      if (isSet(self::KEYWORDS[strtolower($out)])) {
         $out = "PB{$out}";
      }

      if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $out) !== 1) {
         throw new Fault(
            Kinds::InvalidIdentifier,
            "Derived PHP class identifier '{$out}' from '{$raw}' is not a valid PHP identifier.",
         );
      }

      // :
      return $out;
   }

   /**
    * Convert a proto field or RPC name into a Bootgly lint-compliant PHP
    * property/parameter name (PascalCase for objects, camelCase for scalars,
    * digit-leading identifiers safely prefixed, and normalized against
    * `Casing\Analyzer::ACRONYMS`).
    */
   private static function derive (
      string $protoName,
      bool $isObject,
      string $source = '',
      int $line = 0,
      int $column = 0,
   ): string
   {
      $parts = array_values(array_filter(explode('_', $protoName), static fn (string $s): bool => $s !== ''));
      if ($parts === []) {
         throw new Fault(
            Kinds::InvalidIdentifier,
            "Cannot derive a valid PHP property name from '{$protoName}'.",
            $source,
            $line,
            $column,
         );
      }

      $out = '';
      foreach ($parts as $idx => $part) {
         if ($idx === 0) {
            $out .= $isObject ? ucfirst($part) : lcfirst($part);
         }
         else {
            $out .= ucfirst($part);
         }
      }

      if ($out[0] >= '0' && $out[0] <= '9') {
         $out = ($isObject ? 'PB' : 'pb') . $out;
      }

      $out = self::abbreviate($out);

      if (isSet(self::SUPERGLOBALS[$out])) {
         $out = ($isObject ? 'PB' : 'pb') . $out;
      }

      if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $out) !== 1) {
         throw new Fault(
            Kinds::InvalidIdentifier,
            "Derived PHP property name '{$out}' from '{$protoName}' is not a valid PHP identifier.",
            $source,
            $line,
            $column,
         );
      }

      // :
      return $out;
   }

   /**
    * Normalize exact acronym and plural-acronym names (`url` → `URL`,
    * `urls` → `URLs`) to match `Bootgly\ABI\Syntax\Casing\Analyzer`.
    */
   private static function abbreviate (string $name): string
   {
      $upper = strtoupper($name);
      if (isSet(self::ACRONYMS[$upper])) {
         return self::ACRONYMS[$upper];
      }

      if (str_ends_with($name, 's') || str_ends_with($name, 'S')) {
         $stem = strtoupper(substr($name, 0, -1));
         if (isSet(self::ACRONYMS[$stem])) {
            return self::ACRONYMS[$stem] . 's';
         }
      }

      // :
      return $name;
   }

   /**
    * Claim a generated `Message` property name or fail closed on collision or
    * clash with `Message::$Unknowns`.
    *
    * @param array<string,true> $seenProps
    */
   private static function claim (
      array &$seenProps,
      string $prop,
      string $protoField,
      string $messageFullName,
      string $source,
      int $line,
      int $column,
   ): void
   {
      if ($prop === 'Unknowns') {
         throw new Fault(
            Kinds::InvalidCodegen,
            "Field '{$protoField}' on '{$messageFullName}' maps to reserved Message property '\$Unknowns'.",
            $source,
            $line,
            $column,
         );
      }
      if (isSet($seenProps[$prop])) {
         throw new Fault(
            Kinds::InvalidCodegen,
            "Field '{$protoField}' on '{$messageFullName}' collides with another property mapped to '\${$prop}'.",
            $source,
            $line,
            $column,
         );
      }
      $seenProps[$prop] = true;
   }

   /**
    * Compute deterministic enum case names (stripping redundant `<ENUM>_`
    * prefix when safe and collision-free across all values, guarding reserved
    * class constant names, and tracking `allow_alias` secondary constants).
    *
    * @return list<array{case:string,number:int,aliasOf:null|string}>
    */
   private static function expand (Enumeration $Enum, string $source): array
   {
      if ($Enum->values === []) {
         throw new Fault(
            Kinds::InvalidEnum,
            "Enum '{$Enum->fullName}' must contain at least one value.",
            $source,
            $Enum->line,
            $Enum->column,
         );
      }

      $prefix = self::separate($Enum->name) . '_';
      $canStrip = true;
      $strippedCheck = [];

      foreach ($Enum->values as $entry) {
         if (str_starts_with(strtoupper($entry['name']), $prefix) === false) {
            $canStrip = false;
            break;
         }
         $rest = substr($entry['name'], strlen($prefix));
         if ($rest === '' || trim($rest, '_') === '' || preg_match('/^[A-Za-z_]/', $rest) !== 1) {
            $canStrip = false;
            break;
         }
         $candidate = self::classify($rest);
         $key = strtolower($candidate);
         if (isSet($strippedCheck[$key])) {
            $canStrip = false;
            break;
         }
         $strippedCheck[$key] = true;
      }

      /** @var array<string,true> $seenCases */
      $seenCases = [];
      /** @var array<int,string> $primaryByNumber */
      $primaryByNumber = [];
      /** @var list<array{case:string,number:int,aliasOf:null|string}> $result */
      $result = [];

      foreach ($Enum->values as $entry) {
         $raw = $canStrip ? substr($entry['name'], strlen($prefix)) : $entry['name'];
         $caseName = self::classify($raw);
         $lower = strtolower($caseName);

         if (isSet($seenCases[$lower])) {
            throw new Fault(
               Kinds::InvalidCodegen,
               "Enum value '{$entry['name']}' in '{$Enum->fullName}' collides on PHP case '{$caseName}'.",
               $source,
               $Enum->line,
               $Enum->column,
            );
         }
         $seenCases[$lower] = true;

         $num = $entry['number'];
         $aliasOf = $primaryByNumber[$num] ?? null;
         if ($aliasOf === null) {
            $primaryByNumber[$num] = $caseName;
         }

         $result[] = [
            'case' => $caseName,
            'number' => $num,
            'aliasOf' => $aliasOf,
         ];
      }

      // :
      return $result;
   }

   /**
    * Convert a proto enum value token (`FOO_BAR_BAZ`) to a safe PHP enum case
    * identifier (`FooBarBaz`), guarding leading digits, reserved class constant
    * names, and validating the final identifier against PHP syntax.
    */
   private static function classify (string $raw): string
   {
      $parts = array_values(array_filter(explode('_', $raw), static fn (string $s): bool => $s !== ''));
      if ($parts === []) {
         throw new Fault(
            Kinds::InvalidIdentifier,
            "Cannot derive a valid PHP enum case name from '{$raw}'.",
         );
      }

      $out = '';
      foreach ($parts as $part) {
         $out .= ucfirst(strtolower($part));
      }

      if ($out[0] >= '0' && $out[0] <= '9') {
         $out = "PB{$out}";
      }

      $lower = strtolower($out);
      if ($lower === 'class' || $lower === 'self' || $lower === 'parent' || $lower === 'static') {
         $out = "PB{$out}";
      }

      if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $out) !== 1) {
         throw new Fault(
            Kinds::InvalidIdentifier,
            "Derived PHP enum case name '{$out}' from '{$raw}' is not a valid PHP identifier.",
         );
      }

      // :
      return $out;
   }

   /**
    * Derive a unique `UPPER_SNAKE_CASE` constant name for an RPC method on its
    * generated service descriptor class.
    *
    * @param array<string,true> $seenConsts
    */
   private static function capitalize (string $methodName, array &$seenConsts): string
   {
      $base = self::separate($methodName);
      if ($base === '' || ($base[0] >= '0' && $base[0] <= '9')) {
         $base = "RPC_{$base}";
      }
      if (preg_match('/^[A-Z_][A-Z0-9_]*$/D', $base) !== 1) {
         throw new Fault(
            Kinds::InvalidIdentifier,
            "Cannot derive a valid PHP constant name from RPC method '{$methodName}'.",
         );
      }
      if (isSet($seenConsts[$base]) || $base === 'CLASS') {
         $base = "METHOD_{$base}";
      }
      $candidate = $base;
      $n = 2;
      while (isSet($seenConsts[$candidate])) {
         $candidate = "{$base}_{$n}";
         $n++;
      }
      $seenConsts[$candidate] = true;

      // :
      return $candidate;
   }

   /**
    * Convert `CamelCase`/`PascalCase`/`HTTPRequest` to `UPPER_SNAKE_CASE` in a
    * single linear O(N) ASCII pass (immune to PCRE backtracking ReDoS).
    */
   private static function separate (string $name): string
   {
      $len = strlen($name);
      $out = '';
      $prevUnderscore = false;

      // @@
      for ($i = 0; $i < $len; $i++) {
         $ch = $name[$i];
         if ($ch === '_' || $ch === '-') {
            if ($out !== '' && $prevUnderscore === false) {
               $out .= '_';
               $prevUnderscore = true;
            }
            continue;
         }

         $isUpper = $ch >= 'A' && $ch <= 'Z';
         if ($isUpper && $out !== '' && $prevUnderscore === false) {
            $prev = $name[$i - 1];
            $prevLowerOrDigit = ($prev >= 'a' && $prev <= 'z') || ($prev >= '0' && $prev <= '9');
            $prevUpper = $prev >= 'A' && $prev <= 'Z';
            $nextLower = ($i + 1 < $len) && ($name[$i + 1] >= 'a' && $name[$i + 1] <= 'z');

            if ($prevLowerOrDigit || ($prevUpper && $nextLower)) {
               $out .= '_';
            }
         }

         if ($ch >= 'a' && $ch <= 'z') {
            $out .= chr((ord($ch) - 32) & 0xFF);
         }
         else {
            $out .= $ch;
         }
         $prevUnderscore = false;
      }

      // :
      return rtrim($out, '_');
   }

   /**
    * Register a class import (if outside `$currentNs` or aliased) and return the
    * collision-free short name to emit in PHP code.
    *
    * @param array{used:array<string,string>,aliases:array<string,string>} $imports
    */
   private static function alias (
      array &$imports,
      string $fqcn,
      string $currentNs,
      null|string $preferredAlias = null,
   ): string
   {
      // ?: Already imported earlier in this file
      if (isSet($imports['used'][$fqcn])) {
         return $imports['used'][$fqcn];
      }

      $targetNs = self::strip($fqcn);
      $short = self::shorten($fqcn);
      $lowerShort = strtolower($short);

      // ?: Same namespace and no collision with another local/imported short name
      if (
         $targetNs === $currentNs
         && (isSet($imports['aliases'][$lowerShort]) === false || $imports['aliases'][$lowerShort] === $fqcn)
      ) {
         $imports['aliases'][$lowerShort] = $fqcn;

         return $short;
      }

      // @ Choose a collision-free short name or deterministic alias
      $alias = $short;
      if (isSet($imports['aliases'][$lowerShort]) && $imports['aliases'][$lowerShort] !== $fqcn) {
         $candidate = $preferredAlias ?? str_replace('\\', '_', $fqcn);
         $base = $candidate;
         $idx = 2;
         while (isSet($imports['aliases'][strtolower($candidate)]) && $imports['aliases'][strtolower($candidate)] !== $fqcn) {
            $candidate = "{$base}{$idx}";
            $idx++;
         }
         $alias = $candidate;
      }

      $imports['aliases'][strtolower($alias)] = $fqcn;
      $imports['used'][$fqcn] = $alias;

      // :
      return $alias;
   }

   /**
    * Format the `use` import statements sorted strictly by Bootgly's
    * `Imports\Analyzer` order (global classes sorted by `strcasecmp`, 1 blank
    * line, namespaced classes sorted by `strcasecmp`).
    *
    * @param array<string,string> $used `fqcn => shortOrAlias`
    */
   private static function format (array $used): string
   {
      if ($used === []) {
         return '';
      }

      $globals = [];
      $namespaced = [];

      foreach ($used as $fqcn => $alias) {
         $short = self::shorten($fqcn);
         $stmt = $alias === $short ? "use {$fqcn};" : "use {$fqcn} as {$alias};";
         if (str_contains($fqcn, '\\')) {
            $namespaced[] = [$fqcn, $stmt];
         }
         else {
            $globals[] = [$fqcn, $stmt];
         }
      }

      $cmp = static fn (array $a, array $b): int => strcasecmp($a[0], $b[0]);
      usort($globals, $cmp);
      usort($namespaced, $cmp);

      $blocks = [];
      if ($globals !== []) {
         $lines = [];
         foreach ($globals as $entry) {
            $lines[] = $entry[1];
         }
         $blocks[] = implode("\n", $lines);
      }
      if ($namespaced !== []) {
         $lines = [];
         foreach ($namespaced as $entry) {
            $lines[] = $entry[1];
         }
         $blocks[] = implode("\n", $lines);
      }

      // :
      return implode("\n\n", $blocks);
   }

   /**
    * Store a generated file while rejecting unsafe paths and case-insensitive
    * path/class collisions.
    *
    * @param array<string,string> $files
    * @param array<string,string> $seenLower
    */
   private static function guard (
      array &$files,
      array &$seenLower,
      string $relPath,
      string $content,
      string $source,
   ): void
   {
      if (
         $relPath === ''
         || $relPath[0] === '/'
         || str_contains($relPath, '..')
         || preg_match('/^[A-Za-z0-9_\/]+\.php$/D', $relPath) !== 1
      ) {
         throw new Fault(
            Kinds::InvalidCodegen,
            "Unsafe generated PHP output path '{$relPath}'.",
            $source,
         );
      }

      $lower = strtolower($relPath);
      if (isSet($seenLower[$lower])) {
         throw new Fault(
            Kinds::InvalidCodegen,
            "Generated output file collision: '{$relPath}' clashes with '{$seenLower[$lower]}'.",
            $source,
         );
      }

      $seenLower[$lower] = $relPath;
      $files[$relPath] = $content;
   }

   /**
    * Sanitize arbitrary `.proto` text for safe inclusion in comments/PHPDoc,
    * neutralizing NULs, line breaks, docblock closers (`* /`), and PHP close
    * tags (`?>`).
    */
   private static function comment (string $text): string
   {
      $clean = str_replace(["\0", "\r", "\n", '*/', '?>'], ['', ' ', ' ', '* /', '%3F%3E'], $text);

      // :
      return $clean;
   }

   /**
    * Return the namespace prefix of a PHP FQCN (without leading `\`), or `''`.
    */
   private static function strip (string $fqcn): string
   {
      $pos = strrpos($fqcn, '\\');

      // :
      return $pos === false ? '' : substr($fqcn, 0, $pos);
   }

   /**
    * Return the unqualified short class name of a PHP FQCN.
    */
   private static function shorten (string $fqcn): string
   {
      $pos = strrpos($fqcn, '\\');

      // :
      return $pos === false ? $fqcn : substr($fqcn, $pos + 1);
   }
}
