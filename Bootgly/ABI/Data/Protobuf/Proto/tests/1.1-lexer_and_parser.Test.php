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


use function assert;
use function count;
use function memory_get_peak_usage;
use function memory_get_usage;
use function memory_reset_peak_usage;
use function str_contains;
use function str_repeat;

use Bootgly\ABI\Data\Protobuf\Proto;
use Bootgly\ABI\Data\Protobuf\Proto\Fault;
use Bootgly\ABI\Data\Protobuf\Proto\Fault\Kinds;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Proto3 lexer and recursive-descent parser: full proto3 grammar, comments, UTF-16 escapes, contextual keyword types, proto2/edition refusals, encoding & resource limits',
   test: function () {
      $ExpectFault = static function (
         string $source,
         Kinds $Expected,
         int $maxBytes = Proto::MAX_BYTES,
         int $maxDepth = Proto::MAX_DEPTH,
         int $maxTokens = Proto::MAX_TOKENS,
      ): array {
         try {
            Proto::parse($source, 'bad.proto', $maxBytes, $maxDepth, $maxTokens);

            return [false, null];
         }
         catch (Fault $Fault) {
            return [$Fault->Kind === $Expected, $Fault];
         }
      };

      // # 1. Comprehensive valid proto3 document (BOM, comments, escapes, adjacent strings,
      //      nested messages/enums, oneof, map, repeated/optional, reserved ranges/max,
      //      allow_alias, negative enums, aggregate options, 4 RPC streaming modes,
      //      contextual keywords as field names AND as field types)
      $proto = "\xEF\xBB\xBF" . <<<'PROTO'
// Leading line comment
/* Multi-line
   block comment */
syntax = "proto3";

package showcase.v1;

import "common.proto";
import public "shared/meta.proto";

option php_namespace = "Showcase\\V1";
option optimize_for = SPEED;
option hex_opt = 0x10;
option oct_opt = 010;
option neg_opt = -42;
option zero_neg = -0;
option pos_float = +1.5;
option (custom.file_opt) = {
   label: "hello" " " 'world'
   escapes: "\a\b\f\n\r\t\v\\\'\"\?\x41\102\u00E9\U0001F600"
   nested: { nums: [1, -2, 0x10, 010, 1.5, .25, -2e+3] }
};
;

enum Status {
   option allow_alias = true;
   reserved -10 to -5, 99, 100 to max;
   reserved "LEGACY_STATUS";
   STATUS_UNSPECIFIED = 0;
   STATUS_ACTIVE = 1 [deprecated = true];
   STATUS_ENABLED = 1;
   STATUS_NEGATIVE = -1;
}

message Envelope {
   reserved 50, 60 to 70, 500 to max;
   reserved "old_field", "ancient";

   message Nested {
      enum InnerKind {
         INNER_KIND_NONE = 0;
         INNER_KIND_OK = 1;
      }
      InnerKind kind = 1;
      string note = 2;
   }

   int32 id = 1;
   optional string label = 2 [deprecated = true];
   repeated int32 packed_nums = 3 [packed = true];
   repeated sint32 unpacked_nums = 4 [packed = false];
   map<string, Nested> by_key = 5;

   oneof payload {
      string text = 6;
      bytes raw = 7;
      Nested detail = 8;
   }

   // Contextual proto3 keywords used legally as field names
   string message = 9;
   int32 optional = 10;
   bool map = 11;
   string service = 12;
   string stream = 13;
}

// Contextual keywords used legally as message type names (including dotted & labelled forms)
message repeated {
   message Foo { int32 y = 1; }
   int32 x = 1;
}
message optional {
   message Foo { int32 y = 1; }
   int32 x = 1;
}
message extensions { int32 x = 1; }
message extend {
   message Foo { int32 y = 1; }
   int32 x = 1;
}
message required {
   message Foo { int32 y = 1; }
   int32 x = 1;
}
message group { int32 x = 1; }

message KeywordTypes {
   repeated f1 = 1;
   optional f2 = 2;
   extensions f3 = 3;
   extend f4 = 4;
   required f5 = 5;
   group f6 = 6;
   optional group = 7;
   optional group g = 8;
   repeated group gs = 9;
   extend.Foo ef = 10;
   optional repeated.Foo orf = 11;
   repeated optional.Foo rof = 12;
   optional required.Foo oqf = 13;
}

service ShowcaseService {
   rpc Unary (Envelope) returns (Envelope);
   rpc ServerStream (Envelope) returns (stream Envelope) {
      option deprecated = true;
   }
   rpc ClientStream (stream Envelope) returns (Envelope);
   rpc BidiStream (stream Envelope) returns (stream Envelope) { ; }
}
PROTO;

      $Doc = Proto::parse($proto, 'showcase.proto');
      yield assert(
         assertion: $Doc->name === 'showcase.proto'
            && $Doc->package === 'showcase.v1'
            && $Doc->phpNamespace === 'Showcase\\V1'
            && ($Doc->options['optimize_for'] ?? null) === 'SPEED'
            && ($Doc->options['hex_opt'] ?? null) === 16
            && ($Doc->options['oct_opt'] ?? null) === 8
            && ($Doc->options['neg_opt'] ?? null) === -42
            && ($Doc->options['zero_neg'] ?? null) === 0
            && ($Doc->options['pos_float'] ?? null) === 1.5
            && count($Doc->imports) === 2
            && $Doc->imports[0] === ['path' => 'common.proto', 'public' => false]
            && $Doc->imports[1] === ['path' => 'shared/meta.proto', 'public' => true],
         description: 'parses package, php_namespace, scalar/hex/octal/signed options, imports (plain + public), BOM and comments'
      );

      $Status = $Doc->Enums[0];
      yield assert(
         assertion: $Status->name === 'Status'
            && $Status->fullName === 'showcase.v1.Status'
            && $Status->allowAlias === true
            && count($Status->values) === 4
            && $Status->values[3] === ['name' => 'STATUS_NEGATIVE', 'number' => -1]
            && $Status->reservedNumbers === [[-10, -5], [99, 99], [100, 2_147_483_647]]
            && $Status->reservedNames === ['LEGACY_STATUS'],
         description: 'parses enum allow_alias, negative values, reserved ranges with max, and reserved names'
      );

      $Env = $Doc->Messages[0];
      $KwTypes = $Doc->Messages[7];
      yield assert(
         assertion: $Env->name === 'Envelope'
            && $Env->fullName === 'showcase.v1.Envelope'
            && count($Env->Messages) === 1
            && $Env->Messages[0]->fullName === 'showcase.v1.Envelope.Nested'
            && count($Env->Messages[0]->Enums) === 1
            && $Env->Messages[0]->Enums[0]->fullName === 'showcase.v1.Envelope.Nested.InnerKind'
            && count($Env->Fields) === 9
            && $Env->Fields[1]->optional === true && $Env->Fields[1]->deprecated === true
            && $Env->Fields[2]->repeated === true && $Env->Fields[2]->packed === true
            && $Env->Fields[3]->repeated === true && $Env->Fields[3]->packed === false
            && count($Env->Maps) === 1 && $Env->Maps[0]->keyType === 'string' && $Env->Maps[0]->valueType === 'Nested'
            && count($Env->OneOfs) === 1 && $Env->OneOfs[0]->name === 'payload' && count($Env->OneOfs[0]->Fields) === 3
            && $Env->OneOfs[0]->Fields[0]->oneof === 'payload'
            && $Env->reservedNumbers === [[50, 50], [60, 70], [500, 536_870_911]]
            && $Env->reservedNames === ['old_field', 'ancient']
            && count($KwTypes->Fields) === 13
            && $KwTypes->Fields[0]->type === 'repeated' && $KwTypes->Fields[0]->repeated === false
            && $KwTypes->Fields[1]->type === 'optional' && $KwTypes->Fields[1]->optional === false
            && $KwTypes->Fields[2]->type === 'extensions'
            && $KwTypes->Fields[3]->type === 'extend'
            && $KwTypes->Fields[4]->type === 'required'
            && $KwTypes->Fields[5]->type === 'group'
            && $KwTypes->Fields[6]->type === 'optional' && $KwTypes->Fields[6]->name === 'group'
            && $KwTypes->Fields[7]->optional === true && $KwTypes->Fields[7]->type === 'group' && $KwTypes->Fields[7]->name === 'g'
            && $KwTypes->Fields[8]->repeated === true && $KwTypes->Fields[8]->type === 'group' && $KwTypes->Fields[8]->name === 'gs'
            && $KwTypes->Fields[9]->type === 'extend.Foo' && $KwTypes->Fields[9]->name === 'ef'
            && $KwTypes->Fields[10]->optional === true && $KwTypes->Fields[10]->type === 'repeated.Foo'
            && $KwTypes->Fields[11]->repeated === true && $KwTypes->Fields[11]->type === 'optional.Foo'
            && $KwTypes->Fields[12]->optional === true && $KwTypes->Fields[12]->type === 'required.Foo',
         description: 'parses nested messages/enums, repeated/optional/packed/deprecated, map, oneof, reserved, and all contextual keyword field forms (incl. optional/repeated group, extend.Foo, optional repeated.Foo)'
      );

      $Svc = $Doc->Services[0];
      yield assert(
         assertion: $Svc->fullName === 'showcase.v1.ShowcaseService'
            && count($Svc->Methods) === 4
            && $Svc->Methods[0]->clientStreaming === false && $Svc->Methods[0]->serverStreaming === false
            && $Svc->Methods[1]->clientStreaming === false && $Svc->Methods[1]->serverStreaming === true && $Svc->Methods[1]->deprecated === true
            && $Svc->Methods[2]->clientStreaming === true && $Svc->Methods[2]->serverStreaming === false
            && $Svc->Methods[3]->clientStreaming === true && $Svc->Methods[3]->serverStreaming === true,
         description: 'parses service and all 4 RPC streaming cardinalities plus option bodies'
      );

      // # 2. String escapes, UTF-16 `\uD83D\uDE00` surrogate pairs & adjacent string literal concatenation
      $EscDoc = Proto::parse('syntax = "proto3"; option my_str = "A\x42\103\u00E9\U0001F600\uD83D\uDE00" "!" \'\n\t\';');
      yield assert(
         assertion: ($EscDoc->options['my_str'] ?? null) === "ABC\xC3\xA9\xF0\x9F\x98\x80\xF0\x9F\x98\x80!\n\t",
         description: 'decodes hex, octal, \\uHHHH, UTF-16 surrogate pairs (\\uD83D\\uDE00), \\UHHHHHHHH, simple escapes, and adjacent string concatenation'
      );

      // # 3. Proto2 & Edition refusals
      $proto2Cases = [
         'proto2 syntax' => 'syntax = "proto2"; message M { optional int32 a = 1; }',
         'missing syntax' => 'package a; message M { int32 a = 1; }',
         'edition 2023' => 'edition = "2023"; message M { int32 a = 1; }',
         'required label' => 'syntax = "proto3"; message M { required int32 a = 1; }',
         'group field' => 'syntax = "proto3"; message M { optional group Sub = 1 { int32 x = 2; } }',
         'repeated group field' => 'syntax = "proto3"; message M { repeated group Sub = 1 { int32 x = 2; } }',
         'group field with opts' => 'syntax = "proto3"; message M { optional group Sub = 1 [deprecated = true] { int32 x = 2; } }',
         'bare group' => 'syntax = "proto3"; message M { group Sub = 1 { int32 x = 2; } }',
         'extensions' => 'syntax = "proto3"; message M { extensions 100 to 199; }',
         'top extend' => 'syntax = "proto3"; extend Foo { int32 bar = 100; }',
         'nested extend' => 'syntax = "proto3"; message M { extend Foo { int32 bar = 100; } }',
         'nested dotted extend' => 'syntax = "proto3"; message M { extend .pkg.Foo { int32 bar = 100; } }',
         'import weak' => 'syntax = "proto3"; import weak "other.proto";',
         'default option' => 'syntax = "proto3"; message M { int32 a = 1 [default = 5]; }',
      ];
      $proto2Ok = true;
      $proto2Detail = '';
      foreach ($proto2Cases as $label => $src) {
         [$ok, $Fault] = $ExpectFault($src, Kinds::UnsupportedProto2);
         if ($ok === false) {
            $proto2Ok = false;
            $proto2Detail = "{$label}: got " . ($Fault?->Kind->value ?? 'no fault');
            break;
         }
      }
      yield assert(
         assertion: $proto2Ok,
         description: "refuses all proto2/edition constructs with Kinds::UnsupportedProto2 ({$proto2Detail})"
      );

      // # 4. Lexical & encoding refusals (invalid UTF-8, NUL with sourceLine vs Exception::getLine(),
      //      unterminated comment/string, bad escapes, lone surrogates, malformed numbers)
      [$utfOk] = $ExpectFault("syntax = \"proto3\"; // \xFF\xFE\n", Kinds::Syntax);
      [$nulOk, $NulFault] = $ExpectFault("syntax = \"proto3\";\nmessage A {\0}\n", Kinds::Syntax);
      [$cmtOk] = $ExpectFault("syntax = \"proto3\"; /* unterminated", Kinds::Syntax);
      [$strOk] = $ExpectFault("syntax = \"proto3\"; option a = \"line1\nline2\";", Kinds::Syntax);
      [$escOk] = $ExpectFault('syntax = "proto3"; option a = "\q";', Kinds::Syntax);
      [$surHighOk] = $ExpectFault('syntax = "proto3"; option a = "\uD800";', Kinds::Syntax);
      [$surLowOk] = $ExpectFault('syntax = "proto3"; option a = "\uDC00";', Kinds::Syntax);
      [$surBigUOk] = $ExpectFault('syntax = "proto3"; option a = "\U0000D800";', Kinds::Syntax);
      [$hexOk] = $ExpectFault('syntax = "proto3"; option a = 0x;', Kinds::Syntax);
      [$octOk] = $ExpectFault('syntax = "proto3"; option a = 089;', Kinds::Syntax);
      [$sfxOk] = $ExpectFault('syntax = "proto3"; option a = 123abc;', Kinds::Syntax);
      yield assert(
         assertion: $utfOk && $nulOk
            && $NulFault?->sourceLine === 2
            && $NulFault?->column === 12
            && $NulFault?->getLine() !== 2
            && $cmtOk && $strOk && $escOk && $surHighOk && $surLowOk && $surBigUOk && $hexOk && $octOk && $sfxOk,
         description: 'rejects invalid UTF-8, NUL byte (preserving native Exception::getLine() separate from $sourceLine), unterminated comment/string, invalid escapes, lone surrogates, and malformed numbers'
      );

      // # 5. Size, depth, and dense-token (`$maxTokens`) DoS limits
      [$sizeOk] = $ExpectFault('syntax = "proto3"; ' . str_repeat(' ', 200), Kinds::SizeExceeded, maxBytes: 64);
      $deep = 'syntax = "proto3"; ' . str_repeat('message M { ', 10) . str_repeat('} ', 10);
      [$depthOk] = $ExpectFault($deep, Kinds::DepthExceeded, maxDepth: 4);
      $deepOpt = 'syntax = "proto3"; option x = ' . str_repeat('{ a: ', 8) . '1' . str_repeat(' }', 8) . ';';
      [$optDepthOk] = $ExpectFault($deepOpt, Kinds::DepthExceeded, maxDepth: 4);

      memory_reset_peak_usage();
      $memBefore = memory_get_usage(false);
      $semicolonFlood = 'syntax = "proto3";' . str_repeat(';', 1_000_000);
      [$tokFloodOk] = $ExpectFault($semicolonFlood, Kinds::LimitExceeded);
      $memDelta = memory_get_peak_usage(false) - $memBefore;
      unset($semicolonFlood);

      yield assert(
         assertion: Proto::MAX_TOKENS === 262_143
            && $sizeOk && $depthOk && $optDepthOk && $tokFloodOk && $memDelta < 32 * 1_048_576,
         description: 'enforces $maxBytes, $maxDepth, and $maxTokens (262,143 + EOF = 2^18 exact capacity) on 1 MiB dense semicolon flood with < 32 MiB peak memory delta'
      );

      // # 6. Field number, enum range, oneof, map [packed], reserved, and php_namespace injection/keyword guards
      [$fZero] = $ExpectFault('syntax = "proto3"; message M { int32 a = 0; }', Kinds::InvalidField);
      [$fRes1] = $ExpectFault('syntax = "proto3"; message M { int32 a = 19000; }', Kinds::InvalidField);
      [$fRes2] = $ExpectFault('syntax = "proto3"; message M { int32 a = 19999; }', Kinds::InvalidField);
      [$fMax] = $ExpectFault('syntax = "proto3"; message M { int32 a = 536870912; }', Kinds::InvalidField);
      [$eHuge] = $ExpectFault('syntax = "proto3"; enum E { A = 0; B = 2147483648; }', Kinds::InvalidEnum);
      [$eLow] = $ExpectFault('syntax = "proto3"; enum E { A = 0; B = -2147483649; }', Kinds::InvalidEnum);
      [$eEmpty] = $ExpectFault('syntax = "proto3"; enum E {}', Kinds::InvalidEnum);
      [$oRep] = $ExpectFault('syntax = "proto3"; message M { oneof x { repeated int32 a = 1; } }', Kinds::InvalidField);
      [$oOpt] = $ExpectFault('syntax = "proto3"; message M { oneof x { optional int32 a = 1; } }', Kinds::InvalidField);
      [$oMap] = $ExpectFault('syntax = "proto3"; message M { oneof x { map<string, int32> a = 1; } }', Kinds::InvalidField);
      [$oEmpty] = $ExpectFault('syntax = "proto3"; message M { oneof x {} }', Kinds::InvalidField);
      [$mapPackedT] = $ExpectFault('syntax = "proto3"; message M { map<string, int32> m = 1 [packed = true]; }', Kinds::InvalidOption);
      [$mapPackedF] = $ExpectFault('syntax = "proto3"; message M { map<string, int32> m = 1 [packed = false]; }', Kinds::InvalidOption);
      [$rMix] = $ExpectFault('syntax = "proto3"; message M { reserved 1, "a"; }', Kinds::Syntax);
      [$rNeg] = $ExpectFault('syntax = "proto3"; message M { reserved -1; }', Kinds::InvalidField);
      [$rInv] = $ExpectFault('syntax = "proto3"; message M { reserved 10 to 5; }', Kinds::InvalidField);
      [$dupLbl] = $ExpectFault('syntax = "proto3"; message M { optional repeated int32 f = 1; }', Kinds::InvalidField);
      [$dupReqLbl] = $ExpectFault('syntax = "proto3"; message M { optional required int32 f = 1; }', Kinds::UnsupportedProto2);
      [$nsInj, $NsFault] = $ExpectFault('syntax = "proto3"; option php_namespace = "Foo; system(\'id\');";', Kinds::InvalidIdentifier);
      [$nsKw] = $ExpectFault('syntax = "proto3"; option php_namespace = "App\\\\Class\\\\Bad";', Kinds::InvalidIdentifier);
      yield assert(
         assertion: $fZero && $fRes1 && $fRes2 && $fMax && $eHuge && $eLow && $eEmpty
            && $oRep && $oOpt && $oMap && $oEmpty && $mapPackedT && $mapPackedF
            && $rMix && $rNeg && $rInv && $dupLbl && $dupReqLbl
            && $nsInj && str_contains((string) $NsFault?->getMessage(), 'bad.proto:1:')
            && $nsKw,
         description: 'rejects invalid field numbers, int32 enum overflows, empty enums/oneofs, illegal oneof labels, map [packed], mixed/negative/inverted reserved, conflicting labels, and php_namespace injection & reserved PHP keywords'
      );
   }
);
