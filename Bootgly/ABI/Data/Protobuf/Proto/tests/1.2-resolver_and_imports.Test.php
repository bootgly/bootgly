<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\Protobuf\Proto\Tests;


use function array_keys;
use function assert;
use function count;
use function hrtime;
use function implode;
use function str_contains;
use Closure;
use RuntimeException;

use Bootgly\ABI\Data\Protobuf\Proto;
use Bootgly\ABI\Data\Protobuf\Proto\Fault;
use Bootgly\ABI\Data\Protobuf\Proto\Fault\Kinds;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Proto3 resolver: topological imports, import public transitivity, lexical scoping & partial-prefix shadowing, C++ enum scoping, cycle/path-escape/limit/duplicate/reserved-perf validation',
   test: function () {
      $LoadMap = static function (array $files): Closure {
         /** @var array<string,string> $files */
         return static function (string $path) use ($files): string {
            if (isSet($files[$path]) === false) {
               throw new RuntimeException("missing {$path}");
            }

            return $files[$path];
         };
      };

      $ExpectResolveFault = static function (
         string $entry,
         array $files,
         Kinds $Expected,
         int $maxDepth = Proto::MAX_DEPTH,
         int $maxImports = Proto::MAX_IMPORTS,
      ) use ($LoadMap): array {
         try {
            Proto::resolve($entry, $LoadMap($files), maxDepth: $maxDepth, maxImports: $maxImports);

            return [false, null];
         }
         catch (Fault $Fault) {
            return [$Fault->Kind === $Expected, $Fault];
         }
      };

      // # 1. Transitive diamond imports + `import public` re-export + `a/./b.proto` normalization + exact lexical scoping
      $files = [
         'sub/leaf.proto' => <<<'PROTO'
syntax = "proto3";
package common.v1;
message Leaf { string id = 1; }
enum Kind { KIND_ZERO = 0; KIND_ONE = 1; }
PROTO,
         'bridge.proto' => <<<'PROTO'
syntax = "proto3";
package mid.v1;
import public "sub/./leaf.proto";
message Bridge { common.v1.Leaf leaf = 1; }
PROTO,
         'private_dep.proto' => <<<'PROTO'
syntax = "proto3";
package priv;
message Secret { int32 x = 1; }
PROTO,
         'middle.proto' => <<<'PROTO'
syntax = "proto3";
package mid.v1;
import "sub/leaf.proto";
import "private_dep.proto";
message Middle { common.v1.Leaf leaf = 1; priv.Secret sec = 2; }
PROTO,
         'entry.proto' => <<<'PROTO'
syntax = "proto3";
package app.v1;
import "bridge.proto";
import "middle.proto";

message Shadow { string outer = 1; }

message Holder {
   message Shadow { int32 inner = 1; }
   Shadow inner_ref = 1;
   .app.v1.Shadow root_ref = 2;
   common.v1.Leaf via_public = 3;
   common.v1.Kind kind = 4;
   mid.v1.Bridge bridge = 5;
   mid.v1.Middle middle = 6;
}
PROTO,
      ];

      $Resolved = Proto::resolve('entry.proto', $LoadMap($files));
      $Holder = $Resolved['entry.proto']->Messages[1];
      yield assert(
         assertion: array_keys($Resolved) === ['sub/leaf.proto', 'bridge.proto', 'private_dep.proto', 'middle.proto', 'entry.proto']
            && $Holder->Fields[0]->resolvedType === 'app.v1.Holder.Shadow'
            && $Holder->Fields[0]->resolvedKind === 'message'
            && $Holder->Fields[1]->resolvedType === 'app.v1.Shadow'
            && $Holder->Fields[2]->resolvedType === 'common.v1.Leaf'
            && $Holder->Fields[3]->resolvedType === 'common.v1.Kind'
            && $Holder->Fields[3]->resolvedKind === 'enum',
         description: 'resolves diamond imports + a/./b.proto in topological order, exposes `import public` symbols, and obeys protobuf lexical scoping (innermost vs leading `.`)'
      );

      // # 2. Protobuf lexical partial-prefix shadowing (innermost head stops upward walk per protoc)
      [$shadowMsg] = $ExpectResolveFault('a.proto', [
         'a.proto' => <<<'PROTO'
syntax = "proto3";
message Foo { message Bar {} }
message Outer {
   message Foo {}
   Foo.Bar broken = 1;
}
PROTO,
      ], Kinds::UnresolvedType);

      [$shadowPkg] = $ExpectResolveFault('entry.proto', [
         'dep.proto' => 'syntax = "proto3"; package a.b; message Bar {}',
         'entry.proto' => <<<'PROTO'
syntax = "proto3";
import "dep.proto";
message Outer {
   message a {}
   a.b.Bar broken = 1;
}
PROTO,
      ], Kinds::UnresolvedType);

      [$shadowEnum] = $ExpectResolveFault('a.proto', [
         'a.proto' => <<<'PROTO'
syntax = "proto3";
message Foo { message Bar {} }
message Outer {
   enum Foo { FOO_ZERO = 0; }
   Foo.Bar broken = 1;
}
PROTO,
      ], Kinds::UnresolvedType);

      [$shadowSvc] = $ExpectResolveFault('entry.proto', [
         'dep.proto' => 'syntax = "proto3"; message Svc { message Msg {} }',
         'entry.proto' => <<<'PROTO'
syntax = "proto3";
package p;
import "dep.proto";
message Req {}
service Svc { rpc Ping (Req) returns (Req); }
message Uses { Svc.Msg broken = 1; }
PROTO,
      ], Kinds::UnresolvedType);

      // Leading `.` bypasses inner shadow and resolves cleanly
      $Unshadowed = Proto::resolve('a.proto', $LoadMap([
         'a.proto' => <<<'PROTO'
syntax = "proto3";
message Foo { message Bar {} }
message Outer {
   message Foo {}
   .Foo.Bar ok = 1;
}
PROTO,
      ]));

      yield assert(
         assertion: $shadowMsg && $shadowPkg && $shadowEnum && $shadowSvc
            && $Unshadowed['a.proto']->Messages[1]->Fields[0]->resolvedType === 'Foo.Bar',
         description: 'enforces protobuf partial-prefix lexical shadowing (message, package, enum, and service heads halt upward search; leading `.` resolves from root)'
      );

      // # 3. Non-public transitive import is NOT visible to outer importer
      [$nonPublicHidden] = $ExpectResolveFault('entry.proto', [
         'c.proto' => 'syntax = "proto3"; package c; message C { int32 x = 1; }',
         'b.proto' => 'syntax = "proto3"; package b; import "c.proto"; message B { c.C c = 1; }',
         'entry.proto' => 'syntax = "proto3"; package a; import "b.proto"; message A { c.C leaked = 1; }',
      ], Kinds::UnresolvedType);
      yield assert(
         assertion: $nonPublicHidden,
         description: 'hides symbols from non-public transitive imports per proto3 visibility rules'
      );

      // # 4. Circular imports (2-hop cycle and self-import)
      [$cycOk, $CycFault] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; import "b.proto"; message A {}',
         'b.proto' => 'syntax = "proto3"; import "a.proto"; message B {}',
      ], Kinds::CircularImport);
      [$selfCycOk, $SelfCycFault] = $ExpectResolveFault('self.proto', [
         'self.proto' => 'syntax = "proto3"; import "self.proto"; message S {}',
      ], Kinds::CircularImport);
      yield assert(
         assertion: $cycOk && str_contains((string) $CycFault?->getMessage(), 'a.proto -> b.proto -> a.proto')
            && $selfCycOk && str_contains((string) $SelfCycFault?->getMessage(), 'self.proto -> self.proto'),
         description: 'detects multi-hop and self circular imports and names the exact cycle'
      );

      // # 5. Path-escape refusals on BOTH imports and `$entry` BEFORE $Load is ever invoked
      $evilPaths = [
         '../secret.proto',
         'sub/../../secret.proto',
         '/etc/passwd',
         'C:/windows/win.ini',
         'sub\\file.proto',
         'sub//file.proto',
         'file://foo.proto',
         "bad\x01.proto",
      ];
      $escapeOk = true;
      foreach ($evilPaths as $evil) {
         $called = false;
         $SafeLoader = static function (string $path) use (&$called, $evil): string {
            if ($path === 'entry.proto') {
               return 'syntax = "proto3"; import "' . $evil . '";';
            }
            $called = true;

            return '';
         };
         try {
            Proto::resolve('entry.proto', $SafeLoader);
            $escapeOk = false;
            break;
         }
         catch (Fault $Fault) {
            if ($Fault->Kind !== Kinds::PathEscape || $called === true) {
               $escapeOk = false;
               break;
            }
         }
      }
      [$entryEsc] = $ExpectResolveFault('../escape.proto', [], Kinds::PathEscape);
      yield assert(
         assertion: $escapeOk && $entryEsc,
         description: 'rejects every traversal, absolute, drive, backslash, double-slash, URI, and control-byte import or $entry BEFORE invoking $Load'
      );

      // # 6. Import limits, depth limits, missing import, and Proto::compile() missing $Load
      [$limOk] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; import "b.proto"; import "c.proto";',
         'b.proto' => 'syntax = "proto3"; message B {}',
         'c.proto' => 'syntax = "proto3"; message C {}',
      ], Kinds::ImportLimit, maxImports: 1);
      [$depOk] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; import "b.proto";',
         'b.proto' => 'syntax = "proto3"; import "c.proto";',
         'c.proto' => 'syntax = "proto3"; message C {}',
      ], Kinds::DepthExceeded, maxDepth: 2);
      [$missOk] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; import "nope.proto";',
      ], Kinds::ImportNotFound);
      $compileMissingLoad = false;
      try {
         Proto::compile('syntax = "proto3"; import "dep.proto"; message M {}');
      }
      catch (Fault $Fault) {
         $compileMissingLoad = $Fault->Kind === Kinds::ImportNotFound;
      }
      yield assert(
         assertion: $limOk && $depOk && $missOk && $compileMissingLoad,
         description: 'enforces $maxImports, $maxDepth import chains, missing imports, and Proto::compile() missing-$Load refusal'
      );

      // # 7. Semantic validations: duplicates, reserved collisions (fields/maps/oneofs/enum names/numbers),
      //      map keys, packed rules (true & false on non-packable), C++ sibling enum scoping, RPC message-only rules
      [$dupSym] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; package p; import "b.proto"; message X {}',
         'b.proto' => 'syntax = "proto3"; package p; message X {}',
      ], Kinds::DuplicateSymbol);
      [$dupFieldNum] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; message M { int32 a = 1; string b = 1; }',
      ], Kinds::InvalidField);
      [$dupFieldName] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; message M { int32 a = 1; oneof g { string a = 2; } }',
      ], Kinds::InvalidField);
      [$resNumHit] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; message M { reserved 5 to 10; int32 x = 7; }',
      ], Kinds::InvalidField);
      [$resNameHit] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; message M { reserved "secret"; int32 secret = 1; }',
      ], Kinds::InvalidField);
      [$mapResHit] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; message M { reserved 4; map<string, int32> m = 4; }',
      ], Kinds::InvalidField);
      [$oneofResHit] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; message M { reserved "bad"; oneof g { int32 bad = 2; } }',
      ], Kinds::InvalidField);
      [$badMapFloat] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; message M { map<float, string> m = 1; }',
      ], Kinds::InvalidField);
      [$badMapBytes] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; message M { map<bytes, string> m = 1; }',
      ], Kinds::InvalidField);
      [$badPackStrT] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; message M { repeated string s = 1 [packed = true]; }',
      ], Kinds::InvalidOption);
      [$badPackStrF] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; message M { repeated string s = 1 [packed = false]; }',
      ], Kinds::InvalidOption);
      [$badPackBytesF] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; message M { repeated bytes b = 1 [packed = false]; }',
      ], Kinds::InvalidOption);
      [$badPackMsgT] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; message Sub {} message M { repeated Sub s = 1 [packed = true]; }',
      ], Kinds::InvalidOption);
      [$badPackMsgF] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; message Sub {} message M { repeated Sub s = 1 [packed = false]; }',
      ], Kinds::InvalidOption);
      [$badPackSing] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; message M { int32 x = 1 [packed = true]; }',
      ], Kinds::InvalidOption);
      [$enumNoZero] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; enum E { ONE = 1; ZERO = 0; }',
      ], Kinds::InvalidEnum);
      [$enumNoAlias] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; enum E { ZERO = 0; A = 1; B = 1; }',
      ], Kinds::InvalidEnum);
      [$enumResNum] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; enum E { reserved 2; ZERO = 0; TWO = 2; }',
      ], Kinds::InvalidEnum);
      [$enumResName] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; enum E { reserved "OLD"; ZERO = 0; OLD = 1; }',
      ], Kinds::InvalidEnum);
      [$enumSiblingPkg] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; package p; enum A { SHARED = 0; } enum B { SHARED = 0; }',
      ], Kinds::InvalidEnum);
      [$enumSiblingMultiFile] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; package p; import "b.proto"; enum A { SHARED = 0; }',
         'b.proto' => 'syntax = "proto3"; package p; enum B { SHARED = 0; }',
      ], Kinds::InvalidEnum);
      [$enumSiblingMsg] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; message M { enum A { SAME = 0; } enum B { SAME = 0; } }',
      ], Kinds::InvalidEnum);

      // Contextual keyword field types resolve cleanly end-to-end
      $KwResolved = Proto::resolve('kw.proto', $LoadMap([
         'kw.proto' => <<<'PROTO'
syntax = "proto3";
package kw;
message group { int32 x = 1; }
message extend { message Foo { int32 x = 1; } }
message repeated { message Foo { int32 x = 1; } }
message Holder {
   optional group g = 1;
   repeated group gs = 2;
   extend.Foo ef = 3;
   optional repeated.Foo orf = 4;
}
PROTO,
      ]));
      $KwHolder = $KwResolved['kw.proto']->Messages[3];
      $kwResolveOk = $KwHolder->Fields[0]->resolvedType === 'kw.group'
         && $KwHolder->Fields[1]->resolvedType === 'kw.group'
         && $KwHolder->Fields[2]->resolvedType === 'kw.extend.Foo'
         && $KwHolder->Fields[3]->resolvedType === 'kw.repeated.Foo';
      [$rpcEnum] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; enum E { ZERO = 0; } message M {} service S { rpc Bad (E) returns (M); }',
      ], Kinds::InvalidField);
      [$rpcScalar] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; message M {} service S { rpc Bad (M) returns (int32); }',
      ], Kinds::InvalidField);
      [$rpcDup] = $ExpectResolveFault('a.proto', [
         'a.proto' => 'syntax = "proto3"; message M {} service S { rpc Go (M) returns (M); rpc Go (M) returns (M); }',
      ], Kinds::DuplicateSymbol);

      yield assert(
         assertion: $dupSym && $dupFieldNum && $dupFieldName && $resNumHit && $resNameHit
            && $mapResHit && $oneofResHit && $badMapFloat && $badMapBytes
            && $badPackStrT && $badPackStrF && $badPackBytesF && $badPackMsgT && $badPackMsgF && $badPackSing
            && $enumNoZero && $enumNoAlias && $enumResNum && $enumResName
            && $enumSiblingPkg && $enumSiblingMultiFile && $enumSiblingMsg && $kwResolveOk
            && $rpcEnum && $rpcScalar && $rpcDup,
         description: 'enforces all proto3 semantic invariants (duplicates, field/map/oneof/enum reserved collisions, map keys, packed true/false on non-packable, single- and multi-file sibling C++ enum scoping, contextual keyword resolution, RPC message-only types)'
      );

      // # 8. O(R log R + F log R) reserved interval scaling & merged-range hit detection
      $resParts = [];
      $fldParts = [];
      for ($i = 1; $i <= 1_500; $i++) {
         $lo = $i * 4;
         $hi = $lo + 1;
         $resParts[] = "{$lo} to {$hi}";
         $fldParts[] = 'int32 f' . $i . ' = ' . ($lo + 2) . ';';
      }
      $bigProto = "syntax = \"proto3\";\nmessage Big {\n   reserved " . implode(', ', $resParts) . ";\n   " . implode("\n   ", $fldParts) . "\n}\n";
      $t0 = hrtime(true);
      $BigResolved = Proto::resolve('big.proto', $LoadMap(['big.proto' => $bigProto]));
      $bigMs = (hrtime(true) - $t0) / 1_000_000.0;

      $bigCollideProto = "syntax = \"proto3\";\nmessage Big {\n   reserved " . implode(', ', $resParts) . ";\n   int32 hit = 3001;\n}\n";
      [$bigHitOk] = $ExpectResolveFault('big.proto', ['big.proto' => $bigCollideProto], Kinds::InvalidField);

      yield assert(
         assertion: count($BigResolved['big.proto']->Messages[0]->Fields) === 1_500
            && $bigMs < 500.0
            && $bigHitOk,
         description: "resolves 1,500 reserved ranges × 1,500 fields in O(log R) without quadratic slowdown ({$bigMs} ms) and detects mid-range collisions"
      );
   }
);
