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


use const BOOTGLY_ROOT_BASE;
use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use function abs;
use function assert;
use function count;
use function define;
use function defined;
use function dirname;
use function fclose;
use function file_put_contents;
use function function_exists;
use function getenv;
use function hrtime;
use function implode;
use function is_array;
use function is_dir;
use function is_file;
use function is_resource;
use function json_decode;
use function mkdir;
use function proc_close;
use function proc_open;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function str_contains;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function stream_get_contents;
use function var_export;
use Generator;
use RuntimeException;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Data\Protobuf;
use Bootgly\ABI\Data\Protobuf\Message;
use Bootgly\ABI\Data\Protobuf\Proto;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Document;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Enumeration;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Field as ASTField;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Message as ASTMessage;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Method as ASTMethod;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Service as ASTService;
use Bootgly\ABI\Data\Protobuf\Proto\Fault;
use Bootgly\ABI\Data\Protobuf\Proto\Fault\Kinds;
use Bootgly\ABI\Data\Protobuf\Schema;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Ports;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\RPC\GRPC\Metadata;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Context;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Reader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Writer as GRPCWriter;
use Bootgly\WPI\Nodes\RPC_Client_CLI;


return new Test(
   description: 'Proto3 Writer codegen: determinism, license-free output, PHP tag neutralization, alias/collision/keyword safety, O(N) scaling, bootgly lint check, PHPStan Level 9, D6 Schema::$simple, and live 4-mode gRPC loopback',
   test: function () {
      $root = Temporaries::reserve('proto-writer-codegen');
      $genDir = "{$root}/gen";

      $commonProto = <<<'PROTO'
syntax = "proto3";
package gen_common.v1;

enum Color {
   option allow_alias = true;
   COLOR_UNSPECIFIED = 0;
   COLOR_RED = 1;
   COLOR_CRIMSON = 1;
   COLOR_BLUE = 2;
}

enum EdgeStatus {
   EDGE_STATUS__ = 0;
   EDGE_STATUS_OK = 1;
}

message Tag {
   string key = 1;
   string value = 2;
}
PROTO;

      $showcaseProto = <<<'PROTO'
syntax = "proto3";
package gen_showcase.v1;

import "common.proto";

message SumRequest {
   int32 a = 1;
   int32 b = 2;
}

message SumReply {
   int32 result = 1;
}

message KitchenSink {
   message Detail {
      enum State {
         STATE_UNKNOWN = 0;
         STATE_READY = 1;
      }
      State state = 1;
      string note = 2;
   }

   double f_double = 1;
   float f_float = 2;
   int32 f_int32 = 3;
   int64 f_int64 = 4;
   uint32 f_uint32 = 5;
   uint64 f_uint64 = 6;
   sint32 f_sint32 = 7;
   sint64 f_sint64 = 8;
   fixed32 f_fixed32 = 9;
   fixed64 f_fixed64 = 10;
   sfixed32 f_sfixed32 = 11;
   sfixed64 f_sfixed64 = 12;
   bool f_bool = 13;
   string f_string = 14;
   bytes f_bytes = 15;

   gen_common.v1.Color color = 16;
   optional int32 opt_count = 17;
   optional gen_common.v1.Color opt_color = 18;
   repeated int32 packed_ints = 19;
   repeated int32 unpacked_ints = 20 [packed = false];
   repeated gen_common.v1.Tag tags = 21;
   map<string, int32> scores = 22;
   map<int64, Detail> details = 23;
   map<uint64, string> big_labels = 24;

   oneof choice {
      string url = 25;
      Detail detail = 26;
      uint64 big_id = 27;
   }

   // Acronym fields, digit-leading `_1`, and self-reference
   repeated string urls = 28;
   string ip = 29;
   int32 ttl = 30;
   KitchenSink next = 31;
   int32 _1 = 32;
}

// Reserved PHP keyword & framework short-name collision stress
message List {
   string item = 1;
}

message Message {
   string body = 1;
}

service DemoService {
   rpc GetSum (SumRequest) returns (SumReply);
   rpc StreamOut (SumRequest) returns (stream SumReply);
   rpc StreamIn (stream SumRequest) returns (SumReply);
   rpc Chat (stream SumRequest) returns (stream SumReply);
}

// Global class-name alias, superglobal RPC param, & local descriptor-variable collision stress
service Closure {
   rpc SensitiveParameter (SumRequest) returns (SumReply);
   rpc Descriptor (SumRequest) returns (SumReply);
   rpc Registry (SumRequest) returns (SumReply);
   rpc GLOBALS (SumRequest) returns (SumReply);
}
PROTO;

      $Loader = static function (string $path) use ($commonProto): string {
         if ($path === 'common.proto') {
            return $commonProto;
         }
         throw new RuntimeException("not found: {$path}");
      };

      // # 1. Determinism, NO Bootgly MIT license header, `packed: false` pin, `Closure`/`SensitiveParameter`/`Descriptor`+`Registry` alias safety
      $first = Proto::compile($showcaseProto, 'showcase.proto', $Loader);
      $second = Proto::compile($showcaseProto, 'showcase.proto', $Loader);

      $noLicense = true;
      $hasGenHeader = true;
      foreach ($first as $content) {
         if (str_contains($content, 'Bootgly PHP Framework') || str_contains($content, 'Licensed under MIT')) {
            $noLicense = false;
         }
         if (str_starts_with($content, "<?php\n\n// Generated by Bootgly Protobuf compiler. DO NOT EDIT.\n") === false) {
            $hasGenHeader = false;
         }
      }

      $sinkCode = $first['GenShowcase/V1/KitchenSink.php'] ?? '';
      $closureSvcCode = $first['GenShowcase/V1/Closure.php'] ?? '';
      $sensMethodCode = $first['GenShowcase/V1/ClosureClient/SensitiveParameter.php'] ?? '';

      yield assert(
         assertion: $first === $second
            && count($first) >= 18
            && $noLicense
            && $hasGenHeader
            && isSet($first['GenShowcase/V1/SumRequest.php'])
            && isSet($first['GenShowcase/V1/KitchenSink/Detail/State.php'])
            && isSet($first['GenCommon/V1/EdgeStatus.php'])
            && isSet($first['GenShowcase/V1/PBList.php'])
            && isSet($first['GenShowcase/V1/Message.php'])
            && str_contains($sinkCode, 'packed: false')
            && str_contains($sinkCode, 'public int $pb1 = 0;')
            && str_contains($closureSvcCode, 'use Closure as PHPClosure;')
            && str_contains($closureSvcCode, 'null|PHPClosure $Descriptor = null')
            && str_contains($closureSvcCode, 'null|PHPClosure $PBGLOBALS = null')
            && str_contains($closureSvcCode, '$ServiceDescriptor = new Service(self::NAME);')
            && str_contains($sensMethodCode, 'use SensitiveParameter as PHPSensitiveParameter;')
            && str_contains($sensMethodCode, '#[PHPSensitiveParameter]'),
         description: 'generates deterministic license-free PSR-4 files with packed:false, _1->$pb1, EdgeStatus__, Closure/SensitiveParameter import aliasing, superglobal rpc GLOBALS->$PBGLOBALS, and Descriptor+Registry var safety'
      );

      // # 2. Security & fail-closed checks: PHP close-tag breakout neutralization, direct AST invalid identifier, collisions
      $evilFiles = Proto::compile('syntax = "proto3"; package safe; message M { int32 x = 1; }', 'evil?>php.proto');
      $evilCode = $evilFiles['Safe/M.php'] ?? '';
      $tagNeutralized = str_contains($evilCode, '?>') === false && str_contains($evilCode, '// source: evil%3F%3Ephp.proto');

      $directBadAst = false;
      try {
         Proto::generate([
            'bad.proto' => new Document(
               name: 'bad.proto',
               Messages: [new ASTMessage('bad;name', 'bad;name')],
            ),
         ]);
      }
      catch (Fault $Fault) {
         $directBadAst = $Fault->Kind === Kinds::InvalidIdentifier;
      }

      $directEmptyEnum = false;
      try {
         Proto::generate([
            'empty_enum.proto' => new Document(
               name: 'empty_enum.proto',
               Enums: [new Enumeration('Empty', 'Empty', [])],
            ),
         ]);
      }
      catch (Fault $Fault) {
         $directEmptyEnum = $Fault->Kind === Kinds::InvalidEnum;
      }

      $directStrayOneOf = false;
      try {
         Proto::generate([
            'stray_oneof.proto' => new Document(
               name: 'stray_oneof.proto',
               Messages: [
                  new ASTMessage(
                     name: 'BadOneOf',
                     fullName: 'BadOneOf',
                     Fields: [
                        new ASTField(
                           name: 'x',
                           number: 1,
                           type: 'int32',
                           resolvedType: 'int32',
                           resolvedKind: 'scalar',
                           oneof: 'choice',
                        ),
                     ],
                  ),
               ],
            ),
         ]);
      }
      catch (Fault $Fault) {
         $directStrayOneOf = $Fault->Kind === Kinds::InvalidCodegen;
      }

      // Superglobal RPC variants `_GLOBALS` and `g_l_o_b_a_l_s` also rewrite safely to `$PBGLOBALS`
      $underGlobal = Proto::compile('syntax = "proto3"; message Req {} service S { rpc _GLOBALS (Req) returns (Req); }');
      $snakeGlobal = Proto::compile('syntax = "proto3"; message Req {} service S { rpc g_l_o_b_a_l_s (Req) returns (Req); }');
      $superglobalsOk = str_contains($underGlobal['S.php'] ?? '', 'null|Closure $PBGLOBALS = null')
         && str_contains($snakeGlobal['S.php'] ?? '', 'null|Closure $PBGLOBALS = null');

      $propCollide = false;
      try {
         Proto::compile('syntax = "proto3"; message C { int32 foo_bar = 1; int32 fooBar = 2; }');
      }
      catch (Fault $Fault) {
         $propCollide = $Fault->Kind === Kinds::InvalidCodegen;
      }

      $unknownsCollide = false;
      try {
         Proto::compile('syntax = "proto3"; message Inner {} message C { Inner unknowns = 1; }');
      }
      catch (Fault $Fault) {
         $unknownsCollide = $Fault->Kind === Kinds::InvalidCodegen;
      }

      $badNsOverride = false;
      try {
         Proto::compile('syntax = "proto3"; message A { int32 x = 1; }', namespace: 'App\\Class\\Bad');
      }
      catch (Fault $Fault) {
         $badNsOverride = $Fault->Kind === Kinds::InvalidIdentifier;
      }

      // Direct-AST trailing-newline identifier rejection (`PCRE_DOLLAR_ENDONLY` /D)
      $nlFieldRejected = false;
      try {
         Proto::generate([
            'nl_field.proto' => new Document(
               name: 'nl_field.proto',
               Messages: [
                  new ASTMessage(
                     name: 'M',
                     fullName: 'M',
                     Fields: [new ASTField(name: "foo\n", number: 1, type: 'int32', resolvedType: 'int32', resolvedKind: 'scalar')],
                  ),
               ],
            ),
         ]);
      }
      catch (Fault $Fault) {
         $nlFieldRejected = $Fault->Kind === Kinds::InvalidIdentifier;
      }

      $nlEnumRejected = false;
      try {
         Proto::generate([
            'nl_enum.proto' => new Document(
               name: 'nl_enum.proto',
               Enums: [new Enumeration('E', 'E', [['name' => "BAR\n", 'number' => 0]])],
            ),
         ]);
      }
      catch (Fault $Fault) {
         $nlEnumRejected = $Fault->Kind === Kinds::InvalidIdentifier;
      }

      $nlRpcRejected = false;
      try {
         Proto::generate([
            'nl_rpc.proto' => new Document(
               name: 'nl_rpc.proto',
               Messages: [new ASTMessage('Req', 'Req')],
               Services: [
                  new ASTService(
                     name: 'Svc',
                     fullName: 'Svc',
                     Methods: [new ASTMethod("baz\n", 'Req', 'Req', false, 'Req', 'Req', false)],
                  ),
               ],
            ),
         ]);
      }
      catch (Fault $Fault) {
         $nlRpcRejected = $Fault->Kind === Kinds::InvalidIdentifier;
      }

      yield assert(
         assertion: $tagNeutralized && $directBadAst && $directEmptyEnum && $directStrayOneOf && $superglobalsOk && $propCollide && $unknownsCollide && $badNsOverride && $nlFieldRejected && $nlEnumRejected && $nlRpcRejected,
         description: 'neutralizes ?> in // source: comments, rewrites superglobal RPC params, and fails closed on direct invalid AST identifiers (including trailing newlines), empty enums, stray Field::$oneof, property collisions, $Unknowns clash, and reserved-keyword namespace overrides'
      );

      // # 3. O(N) scaling regression guards: 20 KB uppercase `separate()` (ReDoS immunity) + 1,000-method service codegen
      $longUpper = str_repeat('A', 20_000);
      $tSnake = hrtime(true);
      $snakeFiles = Proto::compile("syntax = \"proto3\"; message Req {} service BigName { rpc {$longUpper} (Req) returns (Req); }");
      $snakeMs = (hrtime(true) - $tSnake) / 1_000_000.0;

      $RPCs = [];
      for ($i = 1; $i <= 1_000; $i++) {
         $RPCs[] = "   rpc Call{$i} (Req) returns (Req);";
      }
      $bigSvcProto = "syntax = \"proto3\";\npackage bigsvc;\nmessage Req { int32 id = 1; }\nservice Many {\n" . implode("\n", $RPCs) . "\n}\n";
      $tMany = hrtime(true);
      $manyFiles = Proto::compile($bigSvcProto, 'many.proto');
      $manyMs = (hrtime(true) - $tMany) / 1_000_000.0;

      yield assert(
         assertion: count($snakeFiles) === 4 && $snakeMs < 200.0
            && count($manyFiles) === 1_003 && $manyMs < 500.0,
         description: "codegen stays strictly linear: 20KB uppercase RPC={$snakeMs} ms (<200ms), 1,000-method service={$manyMs} ms (<500ms)"
      );

      // # 4. Write generated files to disk, lint with `bootgly lint check` (ALL 8 rules, 0 exemptions),
      //      and verify cold PHPStan Level 9
      $Autoload = null;
      try {
         foreach ($first as $rel => $code) {
            $full = "{$genDir}/{$rel}";
            $parent = dirname($full);
            if (is_dir($parent) === false) {
               mkdir($parent, 0o775, true);
            }
            file_put_contents($full, $code);
         }

         if (function_exists('proc_open')) {
            // @ 4a. `bootgly lint check` over generated files (ALL 8 rules, ZERO exemptions)
            file_put_contents(
               "{$root}/bootgly",
               "<?php\n"
                  . "define('BOOTGLY_WORKING_BASE', __DIR__);\n"
                  . "define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);\n"
                  . 'require ' . var_export(BOOTGLY_ROOT_BASE . '/autoboot.php', true) . ";\n"
            );
            file_put_contents(
               "{$root}/bootgly.Lint.php",
               <<<'PHP'
<?php
use Bootgly\ABI\Syntax\Analyzers\Rules;
use Bootgly\ABI\Syntax\Lint;

return new Lint(
   version: 1,
   paths: ['gen/'],
   rules: [
      Rules::Imports,
      Rules::Nullables,
      Rules::Promotions,
      Rules::Methods,
      Rules::Spacing,
      Rules::Casing,
      Rules::Sections,
      Rules::Relaxations,
   ],
   Exemptions: [],
);
PHP
            );
            $env = getenv();
            $env['AI_AGENT'] = '1';
            $lintProc = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', "{$root}/bootgly", 'lint', 'check'],
               [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $lintPipes,
               $root,
               $env
            );
            $lintStatus = -1;
            $lintOut = '';
            if (is_resource($lintProc)) {
               $lintOut = (string) stream_get_contents($lintPipes[1]);
               fclose($lintPipes[1]);
               fclose($lintPipes[2]);
               $lintStatus = proc_close($lintProc);
            }
            $lintJson = json_decode($lintOut, true);
            yield assert(
               assertion: $lintStatus === 0
                  && is_array($lintJson)
                  && ($lintJson['result'] ?? null) === 'passed'
                  && ($lintJson['issues']['total'] ?? -1) === 0
                  && ($lintJson['files']['scanned'] ?? 0) === count($first),
               description: "generated PHP files pass `bootgly lint check` with 0 issues and 0 exemptions, got: {$lintOut}"
            );

            // @ 4b. PHPStan Level 9 over generated files
            if (is_file(BOOTGLY_ROOT_BASE . '/vendor/bin/phpstan')) {
               $stanProc = proc_open(
                  [
                     PHP_BINARY,
                     '-d', 'auto_prepend_file=' . BOOTGLY_ROOT_BASE . '/autoboot.php',
                     '-d', 'memory_limit=2G',
                     'vendor/bin/phpstan',
                     'analyse',
                     '--level=9',
                     '--no-progress',
                     '--error-format=raw',
                     $genDir,
                  ],
                  [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                  $stanPipes,
                  BOOTGLY_ROOT_BASE,
                  $env
               );
               $stanStatus = -1;
               $stanOut = '';
               $stanErr = '';
               if (is_resource($stanProc)) {
                  $stanOut = (string) stream_get_contents($stanPipes[1]);
                  $stanErr = (string) stream_get_contents($stanPipes[2]);
                  fclose($stanPipes[1]);
                  fclose($stanPipes[2]);
                  $stanStatus = proc_close($stanProc);
               }
               yield assert(
                  assertion: $stanStatus === 0,
                  description: "generated PHP files pass PHPStan Level 9 cleanly, got status={$stanStatus} out={$stanOut} err={$stanErr}"
               );
            }
         }

         // # 5. Autoload generated classes and verify ALL 15 scalars, OneOf mutual exclusion, + D6 `$Schema->simple === true`
         $Autoload = static function (string $class) use ($genDir): void {
            if (str_starts_with($class, 'GenShowcase\\') || str_starts_with($class, 'GenCommon\\')) {
               $file = $genDir . '/' . str_replace('\\', '/', $class) . '.php';
               if (is_file($file)) {
                  require_once $file;
               }
            }
         };
         spl_autoload_register($Autoload);

         /** @var class-string<Message> $sumReqClass */
         $sumReqClass = 'GenShowcase\\V1\\SumRequest';
         /** @var class-string<Message> $sumRepClass */
         $sumRepClass = 'GenShowcase\\V1\\SumReply';
         $ReqSchema = Schema::compile($sumReqClass);
         $RepSchema = Schema::compile($sumRepClass);

         yield assert(
            assertion: $ReqSchema->simple === true && $RepSchema->simple === true,
            description: 'generated SumRequest & SumReply compile with Schema::$simple === true (hitting D6 Wire::flatten/skim fast lane)'
         );

         /** @var class-string<Message> $sinkClass */
         $sinkClass = 'GenShowcase\\V1\\KitchenSink';
         $colorEnum = 'GenCommon\\V1\\Color';
         $tagClass = 'GenCommon\\V1\\Tag';
         $detailClass = 'GenShowcase\\V1\\KitchenSink\\Detail';
         $stateEnum = 'GenShowcase\\V1\\KitchenSink\\Detail\\State';

         $Sink = new $sinkClass;
         $Sink->fDouble = 3.14159265358979;
         $Sink->fFloat = 1.5;
         $Sink->fInt32 = -42;
         $Sink->fInt64 = -9_000_000_000_000;
         $Sink->fUint32 = 4_000_000_000;
         $Sink->fUint64 = '18446744073709551615';
         $Sink->fSint32 = -123_456;
         $Sink->fSint64 = -9_876_543_210;
         $Sink->fFixed32 = 3_000_000_000;
         $Sink->fFixed64 = '18446744073709551614';
         $Sink->fSfixed32 = -77;
         $Sink->fSfixed64 = -88_000_000_000;
         $Sink->fBool = true;
         $Sink->fString = 'Bootgly proto3';
         $Sink->fBytes = "\x00\x01\xFE\xFF";
         $Sink->color = $colorEnum::Crimson; // alias of Red (= 1)
         $Sink->optCount = 0; // explicit optional zero
         $Sink->optColor = 999; // open-enum unknown numeric value
         $Sink->packedInts = [1, 2, 3];
         $Sink->unpackedInts = [4, 5];
         $Tag = new $tagClass;
         $Tag->key = 'env';
         $Tag->value = 'prod';
         $Sink->Tags = [$Tag];
         $Sink->scores = ['alice' => 10, 'bob' => 20];
         $Detail = new $detailClass;
         $Detail->state = $stateEnum::Ready;
         $Detail->note = 'nested';
         $Sink->Details = [7 => $Detail];
         $Sink->bigLabels = ['18446744073709551615' => 'max'];
         $Sink->URL = 'https://bootgly.com';
         $Sink->URLs = ['https://a.test', 'https://b.test'];
         $Sink->IP = '127.0.0.1';
         $Sink->TTL = 60;
         $Sink->pb1 = 777;
         $Next = new $sinkClass;
         $Next->fString = 'child';
         $Sink->Next = $Next;

         $wire = Protobuf::encode($Sink);
         $Decoded = Protobuf::decode($wire, $sinkClass);

         // Verify #[OneOf('choice')] mutual exclusion (later wire field clears earlier oneof member)
         $Alt = new $sinkClass;
         $Alt->bigId = '18446744073709551615';
         $oneofOverride = Protobuf::decode($wire . Protobuf::encode($Alt), $sinkClass);

         yield assert(
            assertion: $colorEnum::Crimson === $colorEnum::Red
               && abs($Decoded->fDouble - 3.14159265358979) < 1e-12
               && $Decoded->fFloat === 1.5
               && $Decoded->fInt32 === -42
               && $Decoded->fInt64 === -9_000_000_000_000
               && $Decoded->fUint32 === 4_000_000_000
               && $Decoded->fUint64 === '18446744073709551615'
               && $Decoded->fSint32 === -123_456
               && $Decoded->fSint64 === -9_876_543_210
               && $Decoded->fFixed32 === 3_000_000_000
               && $Decoded->fFixed64 === '18446744073709551614'
               && $Decoded->fSfixed32 === -77
               && $Decoded->fSfixed64 === -88_000_000_000
               && $Decoded->fBool === true
               && $Decoded->fString === 'Bootgly proto3'
               && $Decoded->fBytes === "\x00\x01\xFE\xFF"
               && $Decoded->color === $colorEnum::Red
               && $Decoded->optCount === 0
               && $Decoded->optColor === 999
               && $Decoded->packedInts === [1, 2, 3]
               && $Decoded->unpackedInts === [4, 5]
               && count($Decoded->Tags) === 1 && $Decoded->Tags[0]->value === 'prod'
               && $Decoded->scores === ['alice' => 10, 'bob' => 20]
               && $Decoded->Details[7]->state === $stateEnum::Ready
               && $Decoded->bigLabels['18446744073709551615'] === 'max'
               && $Decoded->URL === 'https://bootgly.com'
               && $Decoded->Detail === null
               && $Decoded->bigId === null
               && $Decoded->URLs === ['https://a.test', 'https://b.test']
               && $Decoded->IP === '127.0.0.1'
               && $Decoded->TTL === 60
               && $Decoded->pb1 === 777
               && $Decoded->Next?->fString === 'child'
               && $oneofOverride->URL === null
               && $oneofOverride->bigId === '18446744073709551615',
            description: 'generated Message classes round-trip ALL 15 scalars, allow_alias, open enum, optional zero, packed/unpacked repeated, maps, oneof mutual exclusion, acronym props, _1->$pb1, and self-reference'
         );

         // # 6. Live loopback gRPC 4-mode RPC test + Metadata passthrough + Closure/Descriptor/GLOBALS service instantiation
         $oldDisplay = Display::$segments;
         $savedContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : [];
         $OldDecoder = TCP_Server_CLI::$Decoder;
         $oldDecoders = TCP_Server_CLI::$Decoders;
         $OldProtocols = TCP_Server_CLI::$Protocols;
         $oldListenerProtocols = TCP_Server_CLI::$ListenerProtocols;
         $OldHTTPProtocols = HTTP_Server_CLI::$protocols;
         $oldModes = HTTP_Server_CLI::$modes;
         $oldHTTP2 = HTTP_Server_CLI::$enableHTTP2;
         $oldPorts = HTTP_Server_CLI::$ports;
         $OldEncoder = HTTP_Server_CLI::$Encoder ?? null;

         $Server = null;
         $Stub = null;
         $started = false;
         try {
            Display::show(Display::NONE);
            if (defined('BOOTGLY_PROJECT') === false) {
               $projectFile = BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/fixtures/demo_project.php';
               define('BOOTGLY_PROJECT', require $projectFile);
            }

            $serviceClass = 'GenShowcase\\V1\\DemoService';
            $clientClass = 'GenShowcase\\V1\\DemoServiceClient';
            $closureSvcClass = 'GenShowcase\\V1\\Closure';

            $ClosureService = $closureSvcClass::serve(
               Descriptor: static function (object $Req) use ($sumRepClass): object {
                  $Rep = new $sumRepClass;
                  $Rep->result = $Req->a + $Req->b;

                  return $Rep;
               },
               Registry: static function (object $Req) use ($sumRepClass): object {
                  $Rep = new $sumRepClass;
                  $Rep->result = $Req->a * $Req->b;

                  return $Rep;
               },
               PBGLOBALS: static function (object $Req) use ($sumRepClass): object {
                  $Rep = new $sumRepClass;
                  $Rep->result = $Req->a - $Req->b;

                  return $Rep;
               },
            );

            $Service = $serviceClass::serve(
               GetSum: static function (object $Req) use ($sumRepClass): object {
                  $Rep = new $sumRepClass;
                  $Rep->result = $Req->a + $Req->b;

                  return $Rep;
               },
               StreamOut: static function (object $Req, GRPCWriter $Writer, Context $Context) use ($sumRepClass): void {
                  $trace = $Context->Metadata->get('x-trace');
                  $Context->Trailers->set('x-echo-trace', $trace ?? 'missing');
                  for ($i = 1; $i <= $Req->b; $i++) {
                     $Rep = new $sumRepClass;
                     $Rep->result = $Req->a * $i;
                     $Writer->send($Rep);
                  }
               },
               StreamIn: static function (Reader $Reader) use ($sumRepClass): object {
                  $sum = 0;
                  while (($Req = $Reader->receive()) !== null) {
                     $sum += $Req->a + $Req->b;
                  }
                  $Rep = new $sumRepClass;
                  $Rep->result = $sum;

                  return $Rep;
               },
               Chat: static function (Reader $Reader, GRPCWriter $Writer) use ($sumRepClass): void {
                  while (($Req = $Reader->receive()) !== null) {
                     $Rep = new $sumRepClass;
                     $Rep->result = $Req->a + $Req->b;
                     $Writer->send($Rep);
                  }
               },
            );

            $GRPC = new GRPC([$Service, $ClosureService]);
            $port = Ports::reserve('tcp');
            $Server = new HTTP_Server_CLI(Mode: Modes::Test);
            $Server->configure(new Configs(
               host: '127.0.0.1',
               port: $port,
               workers: 1,
               protocols: Protocols::HTTP2,
            ));
            $Server->on(
               Events::RequestReceived,
               static function (Request $Request, Response $Response, Router $Router) use ($GRPC): Generator {
                  foreach ($GRPC->export() as $entry) {
                     yield $Router->route(...$entry);
                  }
               }
            );
            HTTP_Server_CLI::$Encoder = new Encoder_;

            $Server->start();
            $started = true;
            $ClientNode = new RPC_Client_CLI("http://127.0.0.1:{$port}", timeout: 5);
            $Stub = new $clientClass($ClientNode);

            // 6a. Unary via call() AND multiplexed open()
            $UReq = new $sumReqClass;
            $UReq->a = 17;
            $UReq->b = 25;
            $UReply = $Stub->GetSum->call($UReq, new Metadata(['x-trace' => ['proto-gen']]));
            $UOpen = $Stub->GetSum->open($UReq)->wait();

            // 6b. ServerStream + Metadata passthrough verification
            $SSReq = new $sumReqClass;
            $SSReq->a = 10;
            $SSReq->b = 3;
            $SStream = $Stub->StreamOut->open($SSReq, new Metadata(['x-trace' => ['proto-meta']]));
            $ssVals = [];
            while (($Msg = $SStream->receive()) !== null) {
               $ssVals[] = $Msg->result;
            }
            $echoTrace = $SStream->Trailers->get('x-echo-trace');

            // 6c. ClientStream
            $CStream = $Stub->StreamIn->open();
            for ($i = 1; $i <= 3; $i++) {
               $Part = new $sumReqClass;
               $Part->a = $i;
               $Part->b = $i * 2;
               $CStream->send($Part);
            }
            $CStream->finish();
            $CSReply = $CStream->wait();

            // 6d. BidiStream
            $BStream = $Stub->Chat->open();
            $bidiVals = [];
            foreach ([[2, 3], [4, 5], [10, 20]] as [$x, $y]) {
               $Part = new $sumReqClass;
               $Part->a = $x;
               $Part->b = $y;
               $BStream->send($Part);
               $Echo = $BStream->receive();
               $bidiVals[] = $Echo?->result;
            }
            $BStream->finish();
            $BStream->receive();

            yield assert(
               assertion: $UReply->Message->result === 42
                  && $UOpen->Message->result === 42
                  && $ssVals === [10, 20, 30]
                  && $echoTrace === 'proto-meta'
                  && $CSReply->Message->result === 18
                  && $bidiVals === [5, 9, 30]
                  && $Stub->GetSum === $Stub->GetSum
                  && count($ClosureService->Methods) === 3,
               description: 'generated DemoService::serve() + DemoServiceClient + Closure::serve(PBGLOBALS:) execute all 4 RPC modes + Metadata passthrough live over HTTP/2 on a dynamically reserved port'
            );
         }
         finally {
            $Stub?->close();
            if ($started && $Server !== null) {
               $Server->stop();
            }
            Display::show($oldDisplay);
            TCP_Server_CLI::$context = $savedContext;
            TCP_Server_CLI::$Decoder = $OldDecoder;
            TCP_Server_CLI::$Decoders = $oldDecoders;
            TCP_Server_CLI::$Protocols = $OldProtocols;
            TCP_Server_CLI::$ListenerProtocols = $oldListenerProtocols;
            HTTP_Server_CLI::$protocols = $OldHTTPProtocols;
            HTTP_Server_CLI::$modes = $oldModes;
            HTTP_Server_CLI::$enableHTTP2 = $oldHTTP2;
            HTTP_Server_CLI::$ports = $oldPorts;
            if ($OldEncoder !== null) {
               HTTP_Server_CLI::$Encoder = $OldEncoder;
            }
         }
      }
      finally {
         if ($Autoload !== null) {
            spl_autoload_unregister($Autoload);
         }
         remove_recursively($root);
      }
   }
);
