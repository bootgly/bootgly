<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\Protobuf;


use function class_exists;
use function count;
use function enum_exists;
use function is_a;
use function is_float;
use function is_int;
use function is_subclass_of;
use function ksort;
use function ltrim;
use function pack;
use BackedEnum;
use ReflectionClass;
use ReflectionEnum;
use ReflectionEnumBackedCase;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

use Bootgly\ABI\Data\Protobuf\Failure\Kinds;
use Bootgly\ABI\Data\Protobuf\Field\Types;
use Bootgly\ABI\Data\Protobuf\Schema\Entry;


/**
 * Compiled, statically cached field descriptor for a concrete `Message` class.
 *
 * Inspects `#[Field]`, `#[Map]` and `#[OneOf]` attributes via `ReflectionClass`
 * once per class, validates all proto3 schema invariants upfront and caches
 * entries sorted by ascending field number for deterministic wire encoding.
 *
 * @internal
 */
final class Schema
{
   /** Minimum signed 32-bit integer (`-2^31`) for proto3 enum case validation. */
   private const int INT32_MIN = -2_147_483_648;
   /** Maximum signed 32-bit integer (`2^31 - 1`) for proto3 enum case validation. */
   private const int INT32_MAX = 2_147_483_647;
   /** Packed IEEE-754 +0.0 double bit pattern (8 NUL bytes). */
   private const string ZERO_DOUBLE = "\x00\x00\x00\x00\x00\x00\x00\x00";

   // * Metadata
   /**
    * Static per-class compiled schema cache (zero reflection on hot paths).
    *
    * @var array<class-string<Message>,self>
    */
   private static array $Schemas = [];
   /**
    * Concrete `Message` subclass this schema describes.
    *
    * @var class-string<Message>
    */
   public private(set) string $class;
   /**
    * Compiled field/map entries indexed by field number in ascending order.
    *
    * @var array<int,Entry>
    */
   public private(set) array $Entries;
   /**
    * Oneof groups mapping group name to its member entries in ascending order.
    *
    * @var array<string,array<int,Entry>>
    */
   public private(set) array $Groups;
   /** Whether every compiled entry is a singular implicit-presence scalar/enum. */
   public private(set) bool $simple;
   /** Upper bound in bytes for all fixed/varint scalar fields (tag + max 10B varint). */
   public private(set) int $scalarUpperBound;
   /**
    * 1-byte tag lookup (`($number << 3) | $wire` for fields `#1..#15`) to
    * singular implicit-presence scalar/enum `Entry` descriptors.
    *
    * @var array<int,Entry>
    */
   public private(set) array $FastTags;
   /**
    * 1-byte tag lookup (`($number << 3) | $wire` for fields `#1..#15`) to
    * repeated or map `Entry` descriptors for contiguous run decoding.
    *
    * @var array<int,Entry>
    */
   public private(set) array $RunTags;
   /**
    * 1-byte packed tag lookup (`($number << 3) | 2` for fields `#1..#15`) to
    * packable repeated `Entry` descriptors.
    *
    * @var array<int,Entry>
    */
   public private(set) array $PackTags;


   /**
    * @param class-string<Message> $class Concrete `Message` subclass.
    * @param array<int,Entry> $Entries Compiled entries keyed by field number.
    * @param array<string,array<int,Entry>> $Groups Oneof groups keyed by name.
    */
   private function __construct (string $class, array $Entries, array $Groups)
   {
      $simple = true;
      $scalarUpperBound = 0;
      /** @var array<int,Entry> $FastTags */
      $FastTags = [];
      /** @var array<int,Entry> $RunTags */
      $RunTags = [];
      /** @var array<int,Entry> $PackTags */
      $PackTags = [];

      foreach ($Entries as $Entry) {
         $scalarUpperBound += $Entry->tagLength + 10;

         if ($Entry->fast === false) {
            $simple = false;
         }

         if ($Entry->number <= 15) {
            $tagByte = ($Entry->number << 3) | $Entry->wire;
            if ($Entry->fast) {
               $FastTags[$tagByte] = $Entry;
            }
            else {
               if ($Entry->map
                  || ($Entry->repeated
                     && ($Entry->kind === Entry::KIND_STRING
                        || $Entry->kind === Entry::KIND_BYTES
                        || $Entry->kind === Entry::KIND_MESSAGE))
               ) {
                  $RunTags[$tagByte] = $Entry;
               }
               if ($Entry->repeated && $Entry->pack) {
                  $PackTags[($Entry->number << 3) | 2] = $Entry;
               }
            }
         }
      }

      // * Metadata
      $this->class = $class;
      $this->Entries = $Entries;
      $this->Groups = $Groups;
      $this->simple = $simple;
      $this->scalarUpperBound = $scalarUpperBound;
      $this->FastTags = $FastTags;
      $this->RunTags = $RunTags;
      $this->PackTags = $PackTags;
   }

   /**
    * Compile (or fetch from static cache) the schema for a concrete `Message`
    * subclass.
    *
    * @param string $class Target class name (must be a concrete `Message` subclass).
    *
    * @return self
    *
    * @throws Failure With `Kinds::InvalidSchema` on any invalid class or attribute definition.
    */
   public static function compile (string $class): self
   {
      // ?: Fast cache hit — zero reflection or string normalization overhead
      if (isset(self::$Schemas[$class])) {
         return self::$Schemas[$class];
      }

      $normalized = ltrim($class, '\\');
      if ($normalized !== $class && isset(self::$Schemas[$normalized])) {
         return self::$Schemas[$normalized];
      }

      // ? Validate concrete Message subclass
      if (class_exists($normalized) === false || is_subclass_of($normalized, Message::class) === false) {
         throw new Failure(
            Kinds::InvalidSchema,
            "Protobuf schema class '{$class}' must exist and extend " . Message::class . '.'
         );
      }

      $Reflection = new ReflectionClass($normalized);
      /** @var class-string<Message> $canonical */
      $canonical = $Reflection->getName();

      if (isset(self::$Schemas[$canonical])) {
         return self::$Schemas[$canonical];
      }

      if ($Reflection->isAbstract() || $Reflection->isInterface() || $Reflection->isTrait() || $Reflection->isEnum()) {
         throw new Failure(
            Kinds::InvalidSchema,
            "Protobuf schema class '{$canonical}' must be a concrete class."
         );
      }

      $Constructor = $Reflection->getConstructor();
      if ($Constructor !== null && ($Constructor->isPublic() === false || $Constructor->getNumberOfRequiredParameters() > 0)) {
         throw new Failure(
            Kinds::InvalidSchema,
            "Protobuf schema class '{$canonical}' must be instantiable with zero required constructor arguments."
         );
      }

      // ! Collect and validate annotated properties
      /** @var array<int,Entry> $Entries */
      $Entries = [];
      /** @var array<string,array<int,Entry>> $Groups */
      $Groups = [];

      // @@
      foreach ($Reflection->getProperties() as $Property) {
         $fieldAttrs = $Property->getAttributes(Field::class);
         $mapAttrs = $Property->getAttributes(Map::class);
         $oneofAttrs = $Property->getAttributes(OneOf::class);

         $fieldCount = count($fieldAttrs);
         $mapCount = count($mapAttrs);
         $oneofCount = count($oneofAttrs);

         if ($fieldCount === 0 && $mapCount === 0 && $oneofCount === 0) {
            continue;
         }

         $name = $Property->getName();
         if ($name === 'Unknowns') {
            throw new Failure(
               Kinds::InvalidSchema,
               "Property {$canonical}::\$Unknowns is reserved by Message and cannot carry Protobuf attributes."
            );
         }
         if ($fieldCount > 1 || $mapCount > 1 || $oneofCount > 1) {
            throw new Failure(
               Kinds::InvalidSchema,
               "Property {$canonical}::\${$name} cannot declare duplicate Protobuf attributes."
            );
         }
         if ($fieldCount > 0 && $mapCount > 0) {
            throw new Failure(
               Kinds::InvalidSchema,
               "Property {$canonical}::\${$name} cannot carry both #[Field] and #[Map]."
            );
         }
         if ($oneofCount > 0 && $fieldCount === 0) {
            throw new Failure(
               Kinds::InvalidSchema,
               "Property {$canonical}::\${$name} carries #[OneOf] without #[Field]."
            );
         }
         if ($Property->isPublic() === false
            || $Property->isStatic()
            || $Property->isReadOnly()
            || $Property->isPrivateSet()
            || $Property->isProtectedSet()
         ) {
            throw new Failure(
               Kinds::InvalidSchema,
               "Property {$canonical}::\${$name} must be a public, non-static, writable instance property."
            );
         }

         $PropertyType = $Property->getType();

         // # Map property
         if ($mapCount === 1) {
            $Map = $mapAttrs[0]->newInstance();
            if (isset($Entries[$Map->number])) {
               throw new Failure(
                  Kinds::InvalidSchema,
                  "Duplicate Protobuf field number #{$Map->number} on {$canonical}::\${$name}."
               );
            }
            if (self::accept($PropertyType, 'array') === false) {
               throw new Failure(
                  Kinds::InvalidSchema,
                  "Protobuf map property {$canonical}::\${$name} must accept array."
               );
            }
            if ($Property->hasDefaultValue() === false || $Property->getDefaultValue() !== []) {
               throw new Failure(
                  Kinds::InvalidSchema,
                  "Protobuf map property {$canonical}::\${$name} must default to []."
               );
            }

            [$targetClass, $isEnum] = self::inspect($Map->Value, $Map->class, $canonical, $name);

            $Entries[$Map->number] = new Entry(
               number: $Map->number,
               property: $name,
               Type: $Map->Value,
               repeated: false,
               optional: false,
               packed: false,
               map: true,
               Key: $Map->Key,
               class: $targetClass,
               enum: $isEnum,
               open: $isEnum,
               group: null,
            );

            continue;
         }

         // # Field property
         $Field = $fieldAttrs[0]->newInstance();
         $OneOf = $oneofCount === 1 ? $oneofAttrs[0]->newInstance() : null;

         if (isset($Entries[$Field->number])) {
            throw new Failure(
               Kinds::InvalidSchema,
               "Duplicate Protobuf field number #{$Field->number} on {$canonical}::\${$name}."
            );
         }
         if ($OneOf !== null && ($Field->repeated || $Field->optional)) {
            throw new Failure(
               Kinds::InvalidSchema,
               "Protobuf oneof property {$canonical}::\${$name} cannot be repeated or optional."
            );
         }

         [$targetClass, $isEnum] = self::inspect($Field->Type, $Field->class, $canonical, $name);

         if ($Field->repeated) {
            if (self::accept($PropertyType, 'array') === false) {
               throw new Failure(
                  Kinds::InvalidSchema,
                  "Protobuf repeated property {$canonical}::\${$name} must accept array."
               );
            }
            if ($Property->hasDefaultValue() === false || $Property->getDefaultValue() !== []) {
               throw new Failure(
                  Kinds::InvalidSchema,
                  "Protobuf repeated property {$canonical}::\${$name} must default to []."
               );
            }
            $open = $isEnum;
         }
         else {
            if ($Field->optional || $OneOf !== null || $Field->Type === Types::Message) {
               if ($PropertyType !== null && $PropertyType->allowsNull() === false) {
                  throw new Failure(
                     Kinds::InvalidSchema,
                     "Protobuf nullable property {$canonical}::\${$name} (optional/oneof/message) must allow null."
                  );
               }
               if ($Property->hasDefaultValue() === false || $Property->getDefaultValue() !== null) {
                  throw new Failure(
                     Kinds::InvalidSchema,
                     "Protobuf nullable property {$canonical}::\${$name} (optional/oneof/message) must default to null."
                  );
               }
            }
            else {
               if ($Property->hasDefaultValue() === false) {
                  throw new Failure(
                     Kinds::InvalidSchema,
                     "Protobuf property {$canonical}::\${$name} must declare a default value."
                  );
               }
               if (self::verify($Field->Type, $Property->getDefaultValue(), $targetClass) === false) {
                  throw new Failure(
                     Kinds::InvalidSchema,
                     "Protobuf implicit-presence property {$canonical}::\${$name} must default to the proto3 zero value for '{$Field->Type->value}'."
                  );
               }
            }

            if (self::validate($PropertyType, $Field->Type, $targetClass) === false) {
               throw new Failure(
                  Kinds::InvalidSchema,
                  "Protobuf property {$canonical}::\${$name} PHP type is incompatible with proto3 type '{$Field->Type->value}'."
               );
            }

            $open = $isEnum && self::accept($PropertyType, 'int');
         }

         $Entry = new Entry(
            number: $Field->number,
            property: $name,
            Type: $Field->Type,
            repeated: $Field->repeated,
            optional: $Field->optional,
            packed: $Field->packed,
            map: false,
            Key: null,
            class: $targetClass,
            enum: $isEnum,
            open: $open,
            group: $OneOf?->group,
         );

         $Entries[$Field->number] = $Entry;
         if ($OneOf !== null) {
            $Groups[$OneOf->group][$Field->number] = $Entry;
         }
      }

      // @ Sort entries and oneof groups by ascending field number for deterministic encoding
      ksort($Entries);
      foreach ($Groups as $group => $GroupEntries) {
         ksort($GroupEntries);
         $Groups[$group] = $GroupEntries;
      }

      $Schema = new self($canonical, $Entries, $Groups);
      self::$Schemas[$canonical] = $Schema;

      // :
      return $Schema;
   }

   /**
    * Validate the `$class` argument paired with a `Types` case.
    *
    * Concrete `Message` subclasses are validated without eager recursion so
    * self-referential message graphs compile cleanly.
    *
    * @param Types $Type Declared field or map-value type.
    * @param null|string $target Optional target class name.
    * @param string $owner Owning message class name (for diagnostics).
    * @param string $property Owning property name (for diagnostics).
    *
    * @return array{0:null|class-string<Message>|class-string<BackedEnum>,1:bool}
    *
    * @throws Failure With `Kinds::InvalidSchema`.
    */
   private static function inspect (
      Types $Type,
      null|string $target,
      string $owner,
      string $property,
   ): array
   {
      // # Nested message type
      if ($Type === Types::Message) {
         if ($target === null || class_exists($target) === false || is_subclass_of($target, Message::class) === false) {
            throw new Failure(
               Kinds::InvalidSchema,
               "Protobuf message field {$owner}::\${$property} requires a concrete Message subclass in \$class."
            );
         }

         $TargetReflection = new ReflectionClass($target);
         if ($TargetReflection->isAbstract() || $TargetReflection->isInterface() || $TargetReflection->isTrait() || $TargetReflection->isEnum()) {
            throw new Failure(
               Kinds::InvalidSchema,
               "Protobuf message field {$owner}::\${$property} target '{$target}' must be a concrete class."
            );
         }

         $Constructor = $TargetReflection->getConstructor();
         if ($Constructor !== null && ($Constructor->isPublic() === false || $Constructor->getNumberOfRequiredParameters() > 0)) {
            throw new Failure(
               Kinds::InvalidSchema,
               "Protobuf message field {$owner}::\${$property} target '{$target}' must be instantiable with zero required constructor arguments."
            );
         }

         /** @var class-string<Message> $resolved */
         $resolved = $TargetReflection->getName();

         return [$resolved, false];
      }

      // # Enum type (optional int-backed BackedEnum)
      if ($Type === Types::Enum) {
         if ($target === null) {
            return [null, false];
         }
         if (enum_exists($target) === false) {
            throw new Failure(
               Kinds::InvalidSchema,
               "Protobuf enum field {$owner}::\${$property} target '{$target}' is not an enum."
            );
         }

         $EnumReflection = new ReflectionEnum($target);
         $BackingType = $EnumReflection->getBackingType();
         if ($EnumReflection->isBacked() === false || $BackingType === null || $BackingType->getName() !== 'int') {
            throw new Failure(
               Kinds::InvalidSchema,
               "Protobuf enum field {$owner}::\${$property} target '{$target}' must be an int-backed enum."
            );
         }

         foreach ($EnumReflection->getCases() as $Case) {
            if ($Case instanceof ReflectionEnumBackedCase) {
               $backingValue = $Case->getBackingValue();
               if (is_int($backingValue) === false || $backingValue < self::INT32_MIN || $backingValue > self::INT32_MAX) {
                  throw new Failure(
                     Kinds::InvalidSchema,
                     "Protobuf enum field {$owner}::\${$property} target '{$target}' case '{$Case->getName()}' value exceeds signed 32-bit int32 range."
                  );
               }
            }
         }

         /** @var class-string<BackedEnum> $resolved */
         $resolved = $EnumReflection->getName();

         return [$resolved, true];
      }

      // ? Scalar types must not declare a target class
      if ($target !== null) {
         throw new Failure(
            Kinds::InvalidSchema,
            "Protobuf scalar field {$owner}::\${$property} of type '{$Type->value}' cannot specify \$class."
         );
      }

      // :
      return [null, false];
   }

   /**
    * Validate that a non-repeated, non-map property's PHP type can hold every
    * value produced by decoding `$Type`.
    *
    * @param null|ReflectionType $PropertyType Declared PHP property type, or `null` when untyped.
    * @param Types $Type Declared proto3 field type.
    * @param null|string $targetClass Target `Message` or `BackedEnum` class name, if any.
    *
    * @return bool
    */
   private static function validate (
      null|ReflectionType $PropertyType,
      Types $Type,
      null|string $targetClass,
   ): bool
   {
      // :
      return match ($Type) {
         Types::Double,
         Types::Float => self::accept($PropertyType, 'float'),

         Types::Int32,
         Types::Int64,
         Types::Uint32,
         Types::Sint32,
         Types::Sint64,
         Types::Fixed32,
         Types::Sfixed32,
         Types::Sfixed64 => self::accept($PropertyType, 'int'),

         Types::Uint64,
         Types::Fixed64 => self::accept($PropertyType, 'int') && self::accept($PropertyType, 'string'),

         Types::Bool => self::accept($PropertyType, 'bool'),

         Types::String,
         Types::Bytes => self::accept($PropertyType, 'string'),

         Types::Enum => $targetClass !== null
            ? (self::accept($PropertyType, $targetClass) || self::accept($PropertyType, 'object'))
            : self::accept($PropertyType, 'int'),

         Types::Message => $targetClass !== null
            && (self::accept($PropertyType, $targetClass) || self::accept($PropertyType, 'object')),
      };
   }

   /**
    * Verify that an implicit-presence scalar or enum property's PHP default
    * equals the exact proto3 zero value for `$Type`.
    *
    * @param Types $Type Declared proto3 scalar or enum type.
    * @param mixed $default Property default value from reflection.
    * @param null|string $targetClass Optional bound `BackedEnum` class name.
    *
    * @return bool
    */
   private static function verify (
      Types $Type,
      mixed $default,
      null|string $targetClass,
   ): bool
   {
      // :
      return match ($Type) {
         Types::Int32,
         Types::Int64,
         Types::Uint32,
         Types::Sint32,
         Types::Sint64,
         Types::Fixed32,
         Types::Sfixed32,
         Types::Sfixed64 => $default === 0,

         Types::Uint64,
         Types::Fixed64 => $default === 0 || $default === '0',

         Types::Double,
         Types::Float => (is_float($default) || is_int($default))
            && pack('e', (float) $default) === self::ZERO_DOUBLE,

         Types::Bool => $default === false,

         Types::String,
         Types::Bytes => $default === '',

         Types::Enum => $default === 0
            || ($targetClass !== null && $default instanceof BackedEnum && $default instanceof $targetClass && $default->value === 0),

         Types::Message => false,
      };
   }

   /**
    * Report whether a `ReflectionType` accepts a given PHP type name (including
    * intermediate class/interface supertypes when `$expected` is a class).
    *
    * @param null|ReflectionType $Type Declared property type, or `null` when untyped.
    * @param string $expected Built-in type or class name.
    *
    * @return bool
    */
   private static function accept (null|ReflectionType $Type, string $expected): bool
   {
      // ?: Untyped property accepts any value
      if ($Type === null) {
         return true;
      }

      $isClass = class_exists($expected);

      if ($Type instanceof ReflectionNamedType) {
         $name = $Type->getName();

         return $name === $expected
            || $name === 'mixed'
            || ($isClass && is_a($expected, $name, true));
      }
      if ($Type instanceof ReflectionIntersectionType) {
         if ($isClass === false) {
            return false;
         }
         $Members = $Type->getTypes();
         if ($Members === []) {
            return false;
         }
         foreach ($Members as $Member) {
            if ($Member instanceof ReflectionNamedType === false || is_a($expected, $Member->getName(), true) === false) {
               return false;
            }
         }

         return true;
      }
      if ($Type instanceof ReflectionUnionType) {
         foreach ($Type->getTypes() as $Member) {
            if ($Member instanceof ReflectionNamedType) {
               $name = $Member->getName();
               if ($name === $expected || $name === 'mixed' || ($isClass && is_a($expected, $name, true))) {
                  return true;
               }
            }
            else if (self::accept($Member, $expected)) {
               return true;
            }
         }
      }

      // :
      return false;
   }
}
