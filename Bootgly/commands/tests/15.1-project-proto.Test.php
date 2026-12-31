<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\commands;


use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use function array_merge;
use function array_values;
use function assert;
use function dirname;
use function fclose;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function getenv;
use function glob;
use function is_dir;
use function is_file;
use function is_resource;
use function mkdir;
use function posix_mkfifo;
use function preg_replace;
use function proc_close;
use function proc_open;
use function scandir;
use function sort;
use function str_contains;
use function str_repeat;
use function str_replace;
use function stream_get_contents;
use function strlen;
use function symlink;
use function unlink;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Environment\Agent;


return new Test(
   description: 'CLI: `bootgly project <Name> proto generate|check` (auto-discovery, strict `Proto/` rebase, banner ownership guard, --out/--include/project-dir symlink jails, programmatic routing, same-length drift, FIFO/size/proto2/option/newline refusals)',
   skip: function_exists('proc_open') === false,
   test: function () {
      $dir = Temporaries::reserve('cli-project-proto');
      $root = BOOTGLY_ROOT_DIR;

      $env = getenv();
      foreach ([...array_merge(...array_values(Agent::MARKERS)), 'AI_AGENT', 'BOOTGLY_AGENT_STDOUT_REDIRECTED', 'BOOTGLY_TTY'] as $variable) {
         unset($env[$variable]);
      }
      $env['COLUMNS'] = '300';

      $plain = static fn (string $raw): string => (string) preg_replace('/\e\[[0-9;?]*[a-zA-Z]/', '', $raw);

      $write = static function (string $file, string $content): void {
         $parent = dirname($file);
         if (is_dir($parent) === false) {
            mkdir($parent, 0o775, true);
         }
         file_put_contents($file, $content);
      };

      $runRaw = static function (string $kitDir, array $argv, array $extraEnv = []) use ($env): array {
         /** @var list<string> $argv */
         /** @var array<string,string> $extraEnv */
         $proc = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', "{$kitDir}/bootgly", ...$argv],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $kitDir,
            [...$env, ...$extraEnv]
         );
         if (is_resource($proc) === false) {
            return [-1, '', ''];
         }
         $stdout = (string) stream_get_contents($pipes[1]);
         $stderr = (string) stream_get_contents($pipes[2]);
         fclose($pipes[1]);
         fclose($pipes[2]);
         $code = proc_close($proc);

         return [$code, $stdout, $stderr];
      };

      $runScript = static function (string $kitDir, string $scriptPath) use ($env): array {
         $proc = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $scriptPath],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $kitDir,
            $env
         );
         if (is_resource($proc) === false) {
            return [-1, '', ''];
         }
         $stdout = (string) stream_get_contents($pipes[1]);
         $stderr = (string) stream_get_contents($pipes[2]);
         fclose($pipes[1]);
         fclose($pipes[2]);
         $exit = proc_close($proc);

         return [$exit, $stdout, $stderr];
      };

      try {
         $kit = "{$dir}/kit";
         $appDir = "{$kit}/projects/Billing";
         $evilDir = "{$kit}/projects/BillingEvil";
         $nestedDir = "{$kit}/projects/Demo/Shop";
         $otherDir = "{$kit}/projects/Other";
         $outside = "{$dir}/outside";

         $write("{$kit}/bootgly", <<<PHP
<?php
define('BOOTGLY_WORKING_BASE', __DIR__);
define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);
(include '{$root}autoboot.php') || exit(1);
PHP);
         $write("{$kit}/projects/Bootgly.projects.php", <<<'PHP'
<?php
return [
   'Billing' => ['interfaces' => ['WPI']],
   'BillingEvil' => ['interfaces' => ['WPI']],
   'Demo/HTTP_Server_CLI' => ['interfaces' => ['WPI']],
   'Demo/Shop' => ['interfaces' => ['WPI']],
   'Demo/SymNested' => ['interfaces' => ['WPI']],
   'Other' => ['interfaces' => ['WPI']],
   'SymGroup/Shop' => ['interfaces' => ['WPI']],
   'SymProj' => ['interfaces' => ['WPI']],
];
PHP);
         $write("{$appDir}/Billing.Project.php", <<<'PHP'
<?php
use Bootgly\API\Projects\Project;
return new Project(name: 'Billing', exportable: false, boot: static function (): void {});
PHP);
         $write("{$evilDir}/BillingEvil.Project.php", <<<'PHP'
<?php
use Bootgly\API\Projects\Project;
return new Project(name: 'BillingEvil', exportable: false, boot: static function (): void {});
PHP);
         $write("{$nestedDir}/Shop.Project.php", <<<'PHP'
<?php
use Bootgly\API\Projects\Project;
return new Project(name: 'Demo/Shop', exportable: false, boot: static function (): void {});
PHP);
         $write("{$otherDir}/Other.Project.php", <<<'PHP'
<?php
use Bootgly\API\Projects\Project;
return new Project(name: 'Other', exportable: false, boot: static function (): void {});
PHP);

         $inc1 = "{$appDir}/schemas/inc1";
         $inc2 = "{$appDir}/schemas/inc2";

         $write("{$appDir}/proto/invoice.proto", <<<'PROTO'
syntax = "proto3";
package billing.v1;
option php_namespace = "Billing\\Proto";
message InvoiceRequest { int32 id = 1; }
message InvoiceReply { int32 total = 1; }
service InvoiceService { rpc Fetch (InvoiceRequest) returns (InvoiceReply); }
PROTO);
         // Benign non-proto, hidden dotfile, and `.proto`-suffixed subdir ignored by discover()
         $write("{$appDir}/proto/README.md", "# schemas\n");
         $write("{$appDir}/proto/.hidden.proto", "syntax = \"proto3\";\nmessage Ignored { int32 x = 1; }\n");
         mkdir("{$appDir}/proto/sub.proto", 0o775, true);

         $write("{$nestedDir}/proto/order.proto", <<<'PROTO'
syntax = "proto3";
package shop.v1;
option php_namespace = "Demo\\Shop\\Proto";
message Order { int32 id = 1; }
PROTO);

         $write("{$inc1}/base.proto", <<<'PROTO'
syntax = "proto3";
package shared.v1;
message Base { int32 id = 1; }
PROTO);

         $write("{$inc2}/app.proto", <<<'PROTO'
syntax = "proto3";
package app.v1;
import "base.proto";
message Ping { shared.v1.Base base = 1; string note = 2; }
service PingService { rpc Send (Ping) returns (Ping); }
PROTO);

         $write("{$outside}/secret.proto", <<<'PROTO'
syntax = "proto3";
package secret;
message Secret { string token = 1; }
PROTO);

         $run = static fn (array $args, array $extraEnv = []): array => $runRaw($kit, ['project', 'Billing', 'proto', ...$args], $extraEnv);

         // # 1. Root `bootgly help` has NO top-level `proto`; `project proto` / `--help` / `seed --help` option isolation
         [$rootHelpCode, $rootHelpOut] = $runRaw($kit, ['help']);
         [$verbHelpCode, $verbHelpOut] = $run(['--help']);
         $verbHelpClean = $plain($verbHelpOut);
         [$seedHelpCode, $seedHelpOut] = $runRaw($kit, ['project', 'Billing', 'seed', '--help']);
         $seedHelpClean = $plain($seedHelpOut);
         [$noNameCode, $noNameOut] = $runRaw($kit, ['project', 'proto']);
         $noNameClean = $plain($noNameOut);

         yield assert(
            assertion: $rootHelpCode === 0
               && str_contains($plain($rootHelpOut), "\n│ proto ") === false
               && $verbHelpCode === 0
               && str_contains($verbHelpClean, '--out=<dir>')
               && str_contains($verbHelpClean, '--include=<dir>')
               && str_contains($verbHelpClean, '--namespace=<Ns>')
               && str_contains($verbHelpClean, '--dry-run')
               && str_contains($verbHelpClean, '--check')
               && str_contains($verbHelpClean, '<name>       Project name')
               && str_contains($verbHelpClean, '<action>     generate or check')
               && str_contains($verbHelpClean, 'Preview planned file writes')
               && str_contains($verbHelpClean, 'Preview returned SQL') === false
               && $seedHelpCode === 0
               && str_contains($seedHelpClean, 'Preview returned SQL')
               && str_contains($seedHelpClean, 'Preview planned file writes') === false
               && $noNameCode === 1
               && str_contains($noNameClean, 'Missing required argument'),
            description: 'no top-level `proto` command exists; `project <Name> proto --help`, `seed --help`, and missing `<name>` help isolate options cleanly'
         );

         // # 2. Zero-flag auto-discovery (ignoring README/.hidden.proto/sub.proto/) + strict `Proto/` PSR-4 rebase
         //      for flat (`Billing`) AND nested (`Demo/Shop`) projects + symmetric `project proto <Name> check`
         [$autoCheckCode, $autoCheckOut] = $run(['check']);
         [$altOrderCode, $altOrderOut] = $runRaw($kit, ['project', 'proto', 'Billing', 'check']);
         [$autoGenCode, $autoGenOut] = $run(['generate']);
         $invoiceSvc = "{$appDir}/Proto/InvoiceService.php";
         $invoiceSrc = is_file($invoiceSvc) ? (string) file_get_contents($invoiceSvc) : '';
         [$autoVerifyCode, $autoVerifyOut] = $run(['generate', '--check']);

         [$nestedGenCode, $nestedGenOut] = $runRaw($kit, ['project', 'Demo/Shop', 'proto', 'generate']);
         $nestedOrder = "{$nestedDir}/Proto/Order.php";
         $nestedDoubled = "{$nestedDir}/Proto/Demo/Shop/Proto/Order.php";
         $nestedSrc = is_file($nestedOrder) ? (string) file_get_contents($nestedOrder) : '';

         yield assert(
            assertion: $autoCheckCode === 0 && str_contains($plain($autoCheckOut), 'validated 1 proto3 schema file(s)')
               && $altOrderCode === 0 && str_contains($plain($altOrderOut), 'validated 1 proto3 schema file(s)')
               && $autoGenCode === 0 && str_contains($plain($autoGenOut), 'Generated 5 file(s)')
               && is_file($invoiceSvc)
               && str_contains($invoiceSrc, 'namespace Billing\\Proto;')
               && str_contains($invoiceSrc, 'Generated by Bootgly Protobuf compiler. DO NOT EDIT.')
               && str_contains($invoiceSrc, 'Licensed under MIT') === false
               && $autoVerifyCode === 0 && str_contains($plain($autoVerifyOut), '5 generated file(s) up to date')
               && $nestedGenCode === 0 && str_contains($plain($nestedGenOut), 'Generated 1 file(s)')
               && is_file($nestedOrder) && file_exists($nestedDoubled) === false
               && str_contains($nestedSrc, 'namespace Demo\\Shop\\Proto;'),
            description: 'zero-flag `proto check|generate` ignores benign/hidden/subdir entries, rebases `<Project>\\Proto` for flat and nested projects into `Proto/`, and verifies with `--check`'
         );

         // # 3. Auto-discovery refusals: missing `proto/`, empty `proto/` (with subdir `.proto` only), symlinked `proto/`, symlinked `.proto` dir entry, multiple `.proto` files
         [$noProtoDirCode, $noProtoDirOut] = $runRaw($kit, ['project', 'Other', 'proto', 'check']);
         mkdir("{$otherDir}/proto/only_dir.proto", 0o775, true);
         [$emptyProtoDirCode, $emptyProtoDirOut] = $runRaw($kit, ['project', 'Other', 'proto', 'check']);
         remove_recursively("{$otherDir}/proto");
         mkdir("{$otherDir}/proto", 0o775, true);
         symlink($outside, "{$otherDir}/proto/sym_dir.proto");
         [$symEntryDirCode, $symEntryDirOut] = $runRaw($kit, ['project', 'Other', 'proto', 'check']);
         remove_recursively("{$otherDir}/proto");
         symlink($outside, "{$otherDir}/proto");
         [$symProtoDirCode, $symProtoDirOut] = $runRaw($kit, ['project', 'Other', 'proto', 'check']);
         unlink("{$otherDir}/proto");

         $write("{$appDir}/proto/extra.proto", "syntax = \"proto3\";\npackage billing.v1;\nmessage Extra { int32 x = 1; }\n");
         [$multiProtoCode, $multiProtoOut] = $run(['check']);
         unlink("{$appDir}/proto/extra.proto");

         yield assert(
            assertion: $noProtoDirCode === 1 && str_contains($plain($noProtoDirOut), 'No `proto/` directory')
               && $emptyProtoDirCode === 1 && str_contains($plain($emptyProtoDirOut), 'No `.proto` files found')
               && $symEntryDirCode === 1 && str_contains($plain($symEntryDirOut), 'symlink')
               && $symProtoDirCode === 1 && str_contains($plain($symProtoDirOut), 'Refused symlinked `proto/`')
               && $multiProtoCode === 1 && str_contains($plain($multiProtoOut), 'Multiple `.proto` files found'),
            description: 'auto-discovery fails closed on missing, empty (or subdir-only), symlinked, or multi-file `proto/` directories'
         );

         // # 4. Repeatable `--include` (pre/post/abs + programmatic `Commands::route()` without ambient argv poisoning),
         //      default `proto/` secondary include, `__entry__/` dedupe, `--dry-run`, `--check`, SAME-LENGTH byte drift,
         //      atomic overwrite, empty `.proto` (0 dirs created), and strict `rebase()` refusals (root escape + mixed ns)
         [$checkCode, $checkOut] = $run(['check', 'schemas/inc2/app.proto', '--include=schemas/inc1', '--include=schemas/inc2']);
         [$absCheckCode, $absCheckOut] = $run(['check', "{$inc2}/app.proto", "--include={$inc1}", "--include={$inc2}"]);
         [$dotSegCode] = $run(['check', 'schemas/inc1/./base.proto', '--include=schemas/inc1']);
         [$doubleSlashCode] = $run(['check', 'schemas/inc1//base.proto', '--include=schemas/inc1']);
         [$preFlagCode, $preFlagOut] = $runRaw($kit, ['--include=schemas/inc1', '--include=schemas/inc2', 'project', 'Billing', 'proto', 'check', 'schemas/inc2/app.proto']);

         // Relative entry outside `proto/` importing from default `<project>/proto/`
         $write("{$appDir}/schemas/uses_default_proto.proto", "syntax = \"proto3\";\npackage ext.v1;\nimport \"invoice.proto\";\nmessage Wrap { billing.v1.InvoiceRequest req = 1; }\n");
         [$defProtoImpCode, $defProtoImpOut] = $run(['check', 'schemas/uses_default_proto.proto']);

         // Programmatic `CLI->Commands->route()` preserves repeatable `--include` AND ignores ambient `$_SERVER['argv']`
         $write("{$kit}/scripts/autoboot.php", <<<'PHP'
<?php
return ['scripts' => ['built-in' => [], 'imported' => [], 'user' => ['prog_route.php']]];
PHP);
         $write("{$kit}/scripts/prog_route.php", <<<PHP
<?php
use const Bootgly\\CLI;
use Bootgly\\commands\\ProjectCommand;
define('BOOTGLY_WORKING_BASE', dirname(__DIR__));
define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);
require '{$root}autoboot.php';
CLI->Commands->register(new ProjectCommand);
\$_SERVER['argv'] = ['bootgly', 'project', 'Billing', 'proto', 'check', 'schemas/inc2/app.proto', '--include=schemas/inc1', '--include=schemas/inc2'];
\$okMulti = CLI->Commands->route(['bootgly', 'project', 'Billing', 'proto', 'check', 'schemas/inc2/app.proto', '--include=schemas/inc1', '--include=schemas/inc2']);
\$argvCleared = CLI->Commands->argv === [];
\$okNoPoison = CLI->Commands->route(['bootgly', 'project', 'Billing', 'proto', 'check', 'schemas/inc2/app.proto', '--include=schemas/inc2']);
\$argvCleared2 = CLI->Commands->argv === [];
echo 'PROG:' . (\$okMulti ? '1' : '0') . ':' . (\$okNoPoison ? '1' : '0') . ':' . (\$argvCleared && \$argvCleared2 ? '1' : '0');
PHP);
         [$progCode, $progOut] = $runScript($kit, "{$kit}/scripts/prog_route.php");

         $write("{$appDir}/entry_out/main.proto", "syntax = \"proto3\";\npackage entry_pkg;\nimport \"bridge.proto\";\nmessage EntryMsg { bridge_pkg.Bridge b = 1; }\n");
         $write("{$inc1}/bridge.proto", "syntax = \"proto3\";\npackage bridge_pkg;\nimport \"main.proto\";\nmessage Bridge { inc_main.Leaf l = 1; }\n");
         $write("{$inc1}/main.proto", "syntax = \"proto3\";\npackage inc_main;\nmessage Leaf { int32 id = 1; }\n");
         [$noFalseCycleCode, $noFalseCycleOut] = $run(['check', 'entry_out/main.proto', '--include=schemas/inc1']);
         [$dedupeGen] = $run(['generate', 'entry_out/main.proto', '--out=dedupe_out', '--include=schemas/inc1']);
         $dedupeSrc = is_file("{$appDir}/dedupe_out/EntryPkg/EntryMsg.php") ? (string) file_get_contents("{$appDir}/dedupe_out/EntryPkg/EntryMsg.php") : '';

         $outDir = "{$appDir}/generated";
         [$checkNonExistCode, $checkNonExistOut] = $run(['generate', 'schemas/inc2/app.proto', '--out=generated', '--include=schemas/inc1', '--include=schemas/inc2', '--check']);
         $dirAbsentAfterCheck = is_dir($outDir) === false;

         [$dryCode, $dryOut] = $run(['generate', 'schemas/inc2/app.proto', '--out=generated', '--include=schemas/inc1', '--include=schemas/inc2', '--dry-run']);
         $dirAbsentAfterDry = is_dir($outDir) === false;

         [$genCode, $genOut] = $run(['generate', 'schemas/inc2/app.proto', '--out=generated', '--include=schemas/inc1', '--include=schemas/inc2']);
         $pingFile = "{$outDir}/App/V1/Ping.php";
         $pingSource = is_file($pingFile) ? (string) file_get_contents($pingFile) : '';

         [$rerunCode, $rerunOut] = $run(['generate', 'schemas/inc2/app.proto', '--out=generated', '--include=schemas/inc1', '--include=schemas/inc2']);
         [$verifyOkCode, $verifyOkOut] = $run(['generate', 'schemas/inc2/app.proto', '--out=generated', '--include=schemas/inc1', '--include=schemas/inc2', '--check']);

         // Same-length 1-byte mutation (proves `match()` reads content, not size alone!)
         $sameLenTampered = str_replace('// source: app.proto', '// source: bpp.proto', $pingSource);
         $sameLenOk = strlen($sameLenTampered) === strlen($pingSource) && $sameLenTampered !== $pingSource;
         file_put_contents($pingFile, $sameLenTampered);

         [$dryUpdCode, $dryUpdOut] = $run(['generate', 'schemas/inc2/app.proto', '--out=generated', '--include=schemas/inc1', '--include=schemas/inc2', '--dry-run']);
         [$driftCode, $driftOut] = $run(['generate', 'schemas/inc2/app.proto', '--out=generated', '--include=schemas/inc1', '--include=schemas/inc2', '--check']);
         $stillDrifted = (string) file_get_contents($pingFile) === $sameLenTampered;

         [$overwriteCode, $overwriteOut] = $run(['generate', 'schemas/inc2/app.proto', '--out=generated', '--include=schemas/inc1', '--include=schemas/inc2']);
         $restoredExact = (string) file_get_contents($pingFile) === $pingSource;
         $leftoverTmps = glob("{$outDir}/App/V1/.bootgly-proto-*.tmp") ?: [];

         unlink($pingFile);
         [$missingCode, $missingOut] = $run(['generate', 'schemas/inc2/app.proto', '--out=generated', '--include=schemas/inc1', '--include=schemas/inc2', '--check']);

         // Empty `.proto` (0 declarations) creates NO empty output directory
         $write("{$appDir}/schemas/empty.proto", "syntax = \"proto3\";\npackage empty.v1;\n");
         $emptyOut = "{$appDir}/empty_out";
         [$emptyGenCode, $emptyGenOut] = $run(['generate', 'schemas/empty.proto', '--out=empty_out']);
         $emptyDirAbsent = is_dir($emptyOut) === false;

         // `--namespace` override + non-project-prefixed default `--out` (`Proto/Shared/V1/Base.php`)
         [$nsCode] = $run(['generate', 'schemas/inc1/base.proto', '--out=out_ns', '--namespace=Custom\\Proto']);
         [$defaultPkgCode] = $run(['generate', 'schemas/inc1/base.proto']);

         // Strict `rebase()`: refuses non-`Proto` project namespace root-escalation AND mixed namespaces when `--out` omitted
         $write("{$appDir}/Controllers/AuthController.php", "<?php\nnamespace Billing\\Controllers;\nfinal class AuthController {}\n");
         $write("{$appDir}/schemas/clobber.proto", "syntax = \"proto3\";\noption php_namespace = \"Billing\\\\Controllers\";\nmessage AuthController { string pwn = 1; }\n");
         [$rootRebaseRefusedCode, $rootRebaseRefusedOut] = $run(['generate', 'schemas/clobber.proto']);
         $authIntactAfterRebase = str_contains((string) file_get_contents("{$appDir}/Controllers/AuthController.php"), 'final class AuthController');

         // Explicit `--out=.` (`$cursor === $projectReal`) works on `--dry-run`
         [$dotOutDryCode, $dotOutDryOut] = $run(['generate', 'schemas/inc1/base.proto', '--out=.', '--dry-run']);

         // Compiler-banner guard refuses to overwrite hand-written PHP file (>= 63 bytes to pin exact banner compare, not size-only)
         $write("{$appDir}/Proto/HandWritten.php", "<?php\n\n// Hand-written Billing\\Proto class — must never be overwritten by codegen.\nnamespace Billing\\Proto;\nfinal class HandWritten {}\n");
         $write("{$appDir}/schemas/hand_collision.proto", "syntax = \"proto3\";\noption php_namespace = \"Billing\\\\Proto\";\nmessage HandWritten { string pwn = 1; }\n");
         [$bannerRefusedCode, $bannerRefusedOut] = $run(['generate', 'schemas/hand_collision.proto']);
         $handIntactAfterGen = str_contains((string) file_get_contents("{$appDir}/Proto/HandWritten.php"), 'final class HandWritten');
         [$bannerDryCode, $bannerDryOut] = $run(['generate', 'schemas/hand_collision.proto', '--dry-run']);
         [$bannerChkCode, $bannerChkOut] = $run(['generate', 'schemas/hand_collision.proto', '--check']);

         // Mixed namespace (`Billing\Proto` importing `shared.v1`) fails closed without `--out`, succeeds with `--namespace=Billing\Proto`
         $write("{$appDir}/schemas/mixed.proto", "syntax = \"proto3\";\npackage billing.v1;\noption php_namespace = \"Billing\\\\Proto\";\nimport \"base.proto\";\nmessage Combined { shared.v1.Base b = 1; }\n");
         [$mixedRefusedCode, $mixedRefusedOut] = $run(['generate', 'schemas/mixed.proto', '--include=schemas/inc1']);
         [$mixedNsOkCode] = $run(['generate', 'schemas/mixed.proto', '--include=schemas/inc1', '--namespace=Billing\\Proto']);
         $mixedRebasedOk = is_file("{$appDir}/Proto/Combined.php") && is_file("{$appDir}/Proto/Base.php") && file_exists("{$appDir}/Proto/Billing/Proto/Combined.php") === false;

         yield assert(
            assertion: $checkCode === 0 && str_contains($plain($checkOut), 'validated 2 proto3 schema file(s)')
               && $absCheckCode === 0 && str_contains($plain($absCheckOut), 'validated 2 proto3 schema file(s)')
               && $dotSegCode === 0 && $doubleSlashCode === 0
               && $preFlagCode === 0 && str_contains($plain($preFlagOut), 'validated 2 proto3 schema file(s)')
               && $defProtoImpCode === 0 && str_contains($plain($defProtoImpOut), 'validated 2 proto3 schema file(s)')
               && $progCode === 0 && str_contains($progOut, 'PROG:1:0:1')
               && $noFalseCycleCode === 0 && str_contains($plain($noFalseCycleOut), 'validated 3 proto3 schema file(s)')
               && $dedupeGen === 0 && str_contains($dedupeSrc, '// source: __entry__/main.proto') && str_contains($dedupeSrc, 'entry_out') === false
               && $checkNonExistCode === 1 && str_contains($plain($checkNonExistOut), 'missing') && $dirAbsentAfterCheck
               && $dryCode === 0 && $dirAbsentAfterDry && str_contains($plain($dryOut), 'create')
               && $genCode === 0 && str_contains($plain($genOut), 'Generated 5 file(s)')
               && $rerunCode === 0 && str_contains($plain($rerunOut), '0 created, 0 updated, 5 unchanged')
               && $verifyOkCode === 0 && str_contains($plain($verifyOkOut), '5 generated file(s) up to date')
               && $sameLenOk
               && $dryUpdCode === 0 && str_contains($plain($dryUpdOut), '0 create, 1 update, 4 unchanged')
               && $driftCode === 1 && str_contains($plain($driftOut), 'drift') && $stillDrifted
               && $overwriteCode === 0 && str_contains($plain($overwriteOut), '0 created, 1 updated, 4 unchanged') && $restoredExact
               && $leftoverTmps === []
               && $missingCode === 1 && str_contains($plain($missingOut), 'missing') && file_exists($pingFile) === false
               && $emptyGenCode === 0 && str_contains($plain($emptyGenOut), 'Generated 0 file(s)') && $emptyDirAbsent
               && $nsCode === 0 && is_file("{$appDir}/out_ns/Custom/Proto/Base.php")
               && $defaultPkgCode === 0 && is_file("{$appDir}/Proto/Shared/V1/Base.php")
               && $rootRebaseRefusedCode === 1 && str_contains($plain($rootRebaseRefusedOut), 'Refused automatic root rebase') && $authIntactAfterRebase
               && $dotOutDryCode === 0 && str_contains($plain($dotOutDryOut), 'Shared/V1/Base.php')
               && $bannerRefusedCode === 1 && str_contains($plain($bannerRefusedOut), 'non-generated file') && $handIntactAfterGen
               && $bannerDryCode === 1 && str_contains($plain($bannerDryOut), 'non-generated file')
               && $bannerChkCode === 1 && str_contains($plain($bannerChkOut), 'non-generated file')
               && $mixedRefusedCode === 1 && str_contains($plain($mixedRefusedOut), 'Mixed namespaces')
               && $mixedNsOkCode === 0 && $mixedRebasedOk,
            description: 'repeatable `--include` (CLI & programmatic), same-length byte drift, empty `.proto` 0-dir, strict `Proto/` rebase, banner ownership guard, and mixed-namespace refusal work end-to-end'
         );

         // # 5. Security path-jails: `--out` prefix-confusion (`BillingEvil`), dangling/broken symlinks, intermediate symlinks,
         //      blocking file/dir targets, `--include` symlink & `sym_sub/..` escape, symlinked project dirs (`SymProj`, `Demo/SymNested`),
         //      consumer-kit write refusal into `BOOTGLY_ROOT_DIR/projects/`, ANSI/markup sanitization, and Phase-1 atomic rollback
         symlink("{$outside}/secret.proto", "{$inc1}/link_secret.proto");
         symlink($outside, "{$inc1}/sym_sub");
         symlink($outside, "{$appDir}/schemas/sym_dir");
         mkdir("{$appDir}/other_dir", 0o775, true);

         $write("{$inc2}/evil_link.proto", "syntax = \"proto3\";\nimport \"link_secret.proto\";\nmessage E {}\n");
         $write("{$inc2}/evil_sub_link.proto", "syntax = \"proto3\";\nimport \"sym_sub/secret.proto\";\nmessage E {}\n");
         [$incLinkCode, $incLinkOut] = $run(['check', 'schemas/inc2/evil_link.proto', '--include=schemas/inc1', '--include=schemas/inc2']);
         [$incSubLinkCode, $incSubLinkOut] = $run(['check', 'schemas/inc2/evil_sub_link.proto', '--include=schemas/inc1', '--include=schemas/inc2']);
         [$incRootSymCode, $incRootSymOut] = $run(['check', 'schemas/inc1/base.proto', '--include=schemas/sym_dir']);
         [$incDotDotSymCode, $incDotDotSymOut] = $run(['check', 'schemas/inc1/base.proto', '--include=schemas/inc1/sym_sub/..']);
         [$entrySymCode, $entrySymOut] = $run(['check', 'schemas/inc1/link_secret.proto', '--include=schemas/inc1']);
         [$entrySubDotCode, $entrySubDotOut] = $run(['check', './schemas/inc1/sym_sub/secret.proto', '--include=schemas/inc1']);
         [$entrySubDotDotCode, $entrySubDotDotOut] = $run(['check', 'other_dir/../schemas/inc1/sym_sub/secret.proto', '--include=schemas/inc1']);
         [$entryTrailSlashCode, $entryTrailSlashOut] = $run(['check', 'proto/invoice.proto/']);
         [$entryMissingDotDotCode, $entryMissingDotDotOut] = $run(['check', 'nonexistent/../proto/invoice.proto']);

         $write("{$inc2}/evil_dotdot.proto", "syntax = \"proto3\";\nimport \"../outside/secret.proto\";\nmessage E {}\n");
         [$dotdotCode, $dotdotOut] = $run(['check', 'schemas/inc2/evil_dotdot.proto', '--include=schemas/inc2']);

         // Project-jail escapes on `--out` (including prefix-confusion sibling `BillingEvil`!)
         [$escapeSiblingCode, $escapeSiblingOut] = $run(['generate', 'schemas/inc1/base.proto', '--out=../Other/stolen']);
         [$escapePrefixCode, $escapePrefixOut] = $run(['generate', 'schemas/inc1/base.proto', '--out=../BillingEvil/stolen']);
         [$escapeAbsCode, $escapeAbsOut] = $run(['generate', 'schemas/inc1/base.proto', "--out={$outside}/stolen"]);
         [$rootOutCode, $rootOutOut] = $run(['generate', 'schemas/inc1/base.proto', '--out=/']);

         $symOut = "{$appDir}/sym_out";
         symlink($outside, $symOut);
         [$symOutCode, $symOutMsg] = $run(['generate', 'schemas/inc1/base.proto', '--out=sym_out']);
         [$symSubCode, $symSubMsg] = $run(['generate', 'schemas/inc1/base.proto', '--out=sym_out/sub']);
         [$nonExistDotDotCode, $nonExistDotDotMsg] = $run(['generate', 'schemas/inc1/base.proto', '--out=nonexistent_dir/../out_via_dotdot']);

         // Dangling/broken symlink at `--out` AND inside `--out` (including `--dry-run` + multi-file Phase-1 zero-write check)
         symlink("{$outside}/does_not_exist_target", "{$appDir}/broken_out");
         [$brokenOutCode, $brokenOutMsg] = $run(['generate', 'schemas/inc1/base.proto', '--out=broken_out']);
         $brokenTrapOut = "{$appDir}/broken_trap_out";
         mkdir("{$brokenTrapOut}/Shared/V1", 0o775, true);
         symlink("{$outside}/does_not_exist_leaf.php", "{$brokenTrapOut}/Shared/V1/Base.php");
         [$brokenLeafDryCode, $brokenLeafDryMsg] = $run(['generate', 'schemas/inc1/base.proto', '--out=broken_trap_out', '--dry-run']);
         [$brokenLeafCode, $brokenLeafMsg] = $run(['generate', 'schemas/inc2/app.proto', '--out=broken_trap_out', '--include=schemas/inc1', '--include=schemas/inc2']);
         $brokenTrapZeroWrites = is_file("{$brokenTrapOut}/App/V1/Ping.php") === false;

         // Intermediate symlinked subdir inside `--out`, blocking regular file, and directory-at-target
         $symMidOut = "{$appDir}/sym_mid_out";
         mkdir($symMidOut, 0o775, true);
         symlink("{$appDir}/other_dir", "{$symMidOut}/Shared");
         [$symMidCode, $symMidMsg] = $run(['generate', 'schemas/inc1/base.proto', '--out=sym_mid_out']);

         $blockOut = "{$appDir}/block_out";
         mkdir($blockOut, 0o775, true);
         file_put_contents("{$blockOut}/Shared", 'file blocking dir');
         [$blockFileCode, $blockFileMsg] = $run(['generate', 'schemas/inc1/base.proto', '--out=block_out']);

         $dirTargetOut = "{$appDir}/dir_target_out";
         mkdir("{$dirTargetOut}/Shared/V1/Base.php", 0o775, true);
         [$dirTargetCode, $dirTargetMsg] = $run(['generate', 'schemas/inc1/base.proto', '--out=dir_target_out']);

         $regFile = "{$appDir}/regular_file";
         file_put_contents($regFile, 'not a dir');
         [$regDryCode, $regDryOut] = $run(['generate', 'schemas/inc1/base.proto', '--out=regular_file/sub', '--dry-run']);
         [$regRealCode, $regRealOut] = $run(['generate', 'schemas/inc1/base.proto', '--out=regular_file']);

         // Phase-1 preflight symlink trap on LAST sorted output (`Shared/V1/Base.php` after `App/V1/Ping.php`) -> 0 writes!
         $trapOut = "{$appDir}/trap_out";
         mkdir("{$trapOut}/Shared/V1", 0o775, true);
         symlink("{$outside}/secret.proto", "{$trapOut}/Shared/V1/Base.php");
         [$trapCode, $trapOutText] = $run(['generate', 'schemas/inc2/app.proto', '--out=trap_out', '--include=schemas/inc1', '--include=schemas/inc2']);
         $trapAtomicZeroWrites = is_file("{$trapOut}/App/V1/Ping.php") === false;

         // Symlinked project directories (`SymProj -> Other`, `Demo/SymNested -> ../Other`, intermediate `SymGroup/Shop -> Demo/Shop`) refused
         symlink($otherDir, "{$kit}/projects/SymProj");
         symlink($otherDir, "{$kit}/projects/Demo/SymNested");
         symlink("{$kit}/projects/Demo", "{$kit}/projects/SymGroup");
         [$symProjCode, $symProjOut] = $runRaw($kit, ['project', 'SymProj', 'proto', 'check']);
         [$symNestedProjCode, $symNestedProjOut] = $runRaw($kit, ['project', 'Demo/SymNested', 'proto', 'check']);
         [$symGroupProjCode, $symGroupProjOut] = $runRaw($kit, ['project', 'SymGroup/Shop', 'proto', 'check']);

         // Consumer-kit fallback to shared `BOOTGLY_ROOT_DIR/projects/Demo/HTTP_Server_CLI` refuses `generate`
         [$consumerGenCode, $consumerGenOut] = $runRaw($kit, ['project', 'Demo/HTTP_Server_CLI', 'proto', 'generate', '--dry-run']);

         // Unsanitized ANSI/OSC & Bootgly markup in unregistered project name neutralized
         [$ansiProjCode, $ansiProjRaw] = $runRaw($kit, ['project', "\e]0;pwn\x07@#green:FAKEOK@;", 'proto', 'check']);
         $ansiSanitized = str_contains($ansiProjRaw, "\e]0;pwn") === false && str_contains($ansiProjRaw, "\e[32mFAKEOK") === false;

         $outsideEntries = scandir($outside) ?: [];
         sort($outsideEntries);
         $outsideClean = $outsideEntries === ['.', '..', 'secret.proto']
            && is_dir("{$otherDir}/stolen") === false
            && is_dir("{$evilDir}/stolen") === false
            && is_dir("{$appDir}/out_via_dotdot") === false;

         yield assert(
            assertion: $incLinkCode === 1 && str_contains($plain($incLinkOut), 'symlink')
               && $incSubLinkCode === 1 && str_contains($plain($incSubLinkOut), 'symlink')
               && $incRootSymCode === 1 && str_contains($plain($incRootSymOut), 'symlink')
               && $incDotDotSymCode === 1 && str_contains($plain($incDotDotSymOut), 'symlink')
               && $entrySymCode === 1 && str_contains($plain($entrySymOut), 'symlink')
               && $entrySubDotCode === 1 && str_contains($plain($entrySubDotOut), 'symlink')
               && $entrySubDotDotCode === 1 && str_contains($plain($entrySubDotDotOut), 'symlink')
               && $entryTrailSlashCode === 1 && str_contains($plain($entryTrailSlashOut), 'Invalid')
               && $entryMissingDotDotCode === 1 && str_contains($plain($entryMissingDotDotOut), '..')
               && $dotdotCode === 1 && str_contains($plain($dotdotOut), 'traversal')
               && $escapeSiblingCode === 1 && str_contains($plain($escapeSiblingOut), 'outside project')
               && $escapePrefixCode === 1 && str_contains($plain($escapePrefixOut), 'outside project')
               && $escapeAbsCode === 1 && str_contains($plain($escapeAbsOut), 'outside project')
               && $rootOutCode === 1 && str_contains($plain($rootOutOut), 'filesystem root')
               && $symOutCode === 1 && str_contains($plain($symOutMsg), 'symlink')
               && $symSubCode === 1 && str_contains($plain($symSubMsg), 'symlink')
               && $nonExistDotDotCode === 1 && str_contains($plain($nonExistDotDotMsg), '..')
               && $brokenOutCode === 1 && str_contains($plain($brokenOutMsg), 'symlink')
               && $brokenLeafDryCode === 1 && str_contains($plain($brokenLeafDryMsg), 'symlink')
               && $brokenLeafCode === 1 && str_contains($plain($brokenLeafMsg), 'symlink')
               && $brokenTrapZeroWrites
               && $symMidCode === 1 && str_contains($plain($symMidMsg), 'symlink')
               && $blockFileCode === 1 && str_contains($plain($blockFileMsg), 'Non-directory')
               && $dirTargetCode === 1 && str_contains($plain($dirTargetMsg), 'Directory exists')
               && $regDryCode === 1 && str_contains($plain($regDryOut), 'not a directory')
               && $regRealCode === 1 && str_contains($plain($regRealOut), 'not a directory')
               && $trapCode === 1 && str_contains($plain($trapOutText), 'symlink')
               && $trapAtomicZeroWrites
               && $symProjCode === 1 && str_contains($plain($symProjOut), 'symbolic link')
               && $symNestedProjCode === 1 && str_contains($plain($symNestedProjOut), 'symbolic link')
               && $symGroupProjCode === 1 && str_contains($plain($symGroupProjOut), 'symbolic link')
               && $consumerGenCode === 1 && str_contains($plain($consumerGenOut), 'shared framework project')
               && $ansiProjCode === 1 && $ansiSanitized
               && $outsideClean,
            description: 'enforces strict `--out`, `--include`, and project-dir symlink/prefix-confusion jails, consumer read-only guard, ANSI sanitization, and Phase-1 atomic rollback with 0 outside writes'
         );

         // # 6. Non-regular FIFO refusal (entry `.proto` AND target inside `--out`, never hangs)
         if (function_exists('posix_mkfifo')) {
            $fifoEntry = "{$appDir}/pipe_entry.proto";
            $fifoOut = "{$appDir}/fifo_out";
            mkdir("{$fifoOut}/Shared/V1", 0o775, true);
            posix_mkfifo($fifoEntry, 0o600);
            posix_mkfifo("{$fifoOut}/Shared/V1/Base.php", 0o600);

            [$fifoEntryCode, $fifoEntryOut] = $run(['check', 'pipe_entry.proto']);
            [$fifoTargetCode, $fifoTargetOut] = $run(['generate', 'schemas/inc1/base.proto', '--out=fifo_out', '--check']);

            yield assert(
               assertion: $fifoEntryCode === 1 && str_contains($plain($fifoEntryOut), 'regular file')
                  && $fifoTargetCode === 1 && str_contains($plain($fifoTargetOut), 'Non-regular'),
               description: 'refuses FIFO non-regular files at entry and `--out` targets immediately without blocking'
            );
         }

         // # 7. Oversize (> 1 MiB), circular import, proto2, trailing newline in `--namespace`, invalid flags/actions, unregistered project
         $write("{$appDir}/oversize.proto", 'syntax = "proto3";' . str_repeat(' ', 1_048_600));
         [$overCode, $overOut] = $run(['check', 'oversize.proto']);

         $write("{$appDir}/cyc_a.proto", "syntax = \"proto3\";\nimport \"cyc_b.proto\";\nmessage A {}\n");
         $write("{$appDir}/cyc_b.proto", "syntax = \"proto3\";\nimport \"cyc_a.proto\";\nmessage B {}\n");
         [$cycCode, $cycOut] = $run(['check', 'cyc_a.proto']);

         $write("{$appDir}/legacy.proto", "syntax = \"proto2\";\nmessage Old { required int32 id = 1; }\n");
         [$p2Code, $p2Out] = $run(['check', 'legacy.proto']);

         [$nlNsCode, $nlNsOut] = $run(['generate', 'schemas/empty.proto', "--namespace=class\n"]);
         [$bothModesCode, $bothModesOut] = $run(['generate', 'schemas/inc1/base.proto', '--dry-run', '--check']);
         [$unkFlagCode, $unkFlagOut] = $run(['check', 'schemas/inc1/base.proto', '--bogus']);
         [$unkGenFlagCode, $unkGenFlagOut] = $run(['generate', 'schemas/inc1/base.proto', '--bogus']);
         [$badDryValCode, $badDryValOut] = $run(['generate', 'schemas/inc1/base.proto', '--dry-run=1']);
         [$badChkValCode, $badChkValOut] = $run(['generate', 'schemas/inc1/base.proto', '--check=1']);
         [$checkDryNoteCode, $checkDryNoteOut] = $run(['check', 'schemas/inc1/base.proto', '--dry-run']);
         $checkDryNotePlain = $plain($checkDryNoteOut);
         [$badCheckFlagCode, $badCheckFlagOut] = $run(['check', 'schemas/inc1/base.proto', '--out=nope']);
         [$emptyOutCode, $emptyOutOut] = $run(['generate', 'schemas/inc1/base.proto', '--out=']);
         [$missingIncCode, $missingIncOut] = $run(['check', 'schemas/inc1/base.proto', '--include=does_not_exist']);
         [$emptyIncCode, $emptyIncOut] = $run(['check', 'schemas/inc1/base.proto', '--include=']);
         [$bareIncCode, $bareIncOut] = $run(['check', 'schemas/inc1/base.proto', '--include']);
         [$mixedBareIncCode, $mixedBareIncOut] = $run(['check', 'schemas/inc1/base.proto', '--include', '--include=schemas/inc1']);
         [$mixedEmptyIncCode, $mixedEmptyIncOut] = $run(['check', 'schemas/inc1/base.proto', '--include=', '--include=schemas/inc1']);
         [$emptyNsCode, $emptyNsOut] = $run(['generate', 'schemas/inc1/base.proto', '--namespace=']);
         [$extraGenArgCode, $extraGenArgOut] = $run(['generate', 'schemas/inc1/base.proto', 'extra.proto']);
         [$extraChkArgCode, $extraChkArgOut] = $run(['check', 'schemas/inc1/base.proto', 'extra.proto']);
         [$missingActCode, $missingActOut] = $run([]);
         $missingActPlain = $plain($missingActOut);
         [$badActCode, $badActOut] = $run(['bogus']);
         [$unknownProjCode, $unknownProjOut] = $runRaw($kit, ['project', 'Ghost', 'proto', 'check']);

         yield assert(
            assertion: $overCode === 1 && str_contains($plain($overOut), 'exceeds limit')
               && $cycCode === 1 && str_contains($plain($cycOut), 'Circular import')
               && $p2Code === 1 && str_contains($plain($p2Out), 'proto3')
               && $nlNsCode === 1 && str_contains($plain($nlNsOut), 'Invalid PHP namespace')
               && $bothModesCode === 1 && str_contains($plain($bothModesOut), 'cannot be combined')
               && $unkFlagCode === 1 && str_contains($plain($unkFlagOut), '--bogus')
               && $unkGenFlagCode === 1 && str_contains($plain($unkGenFlagOut), '--bogus')
               && $badDryValCode === 1 && str_contains($plain($badDryValOut), 'does not accept a value')
               && $badChkValCode === 1 && str_contains($plain($badChkValOut), 'does not accept a value')
               && $checkDryNoteCode === 1 && str_contains($checkDryNotePlain, '(proto)') && str_contains($checkDryNotePlain, '(seed)')
               && $badCheckFlagCode === 1 && str_contains($plain($badCheckFlagOut), '--out')
               && $emptyOutCode === 1 && str_contains($plain($emptyOutOut), '--out=<dir>')
               && $missingIncCode === 1 && str_contains($plain($missingIncOut), 'Include directory not found')
               && $emptyIncCode === 1 && str_contains($plain($emptyIncOut), '--include=<dir>')
               && $bareIncCode === 1 && str_contains($plain($bareIncOut), '--include=<dir>')
               && $mixedBareIncCode === 1 && str_contains($plain($mixedBareIncOut), '--include=<dir>')
               && $mixedEmptyIncCode === 1 && str_contains($plain($mixedEmptyIncOut), '--include=<dir>')
               && $emptyNsCode === 1 && str_contains($plain($emptyNsOut), '--namespace=<Ns>')
               && $extraGenArgCode === 1 && str_contains($plain($extraGenArgOut), 'Unexpected extra argument')
               && $extraChkArgCode === 1 && str_contains($plain($extraChkArgOut), 'Unexpected extra argument')
               && $missingActCode === 1 && str_contains($missingActPlain, 'Missing action') && str_contains($missingActPlain, 'bootgly project Billing proto --help')
               && $badActCode === 1 && str_contains($plain($badActOut), 'Unknown action')
               && $unknownProjCode === 1 && str_contains($plain($unknownProjOut), 'Project not registered'),
            description: 'refuses >1MiB files, circular imports, proto2, trailing newline namespace, invalid flags/values/actions, bare/empty `--include`, extra args, and unregistered projects with exact diagnostics'
         );
      }
      finally {
         remove_recursively($dir);
      }
   }
);
