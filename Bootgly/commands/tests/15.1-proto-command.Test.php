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


use const BOOTGLY_ROOT_BASE;
use const PHP_BINARY;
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
use function str_contains;
use function str_repeat;
use function stream_get_contents;
use function symlink;
use function unlink;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'CLI: `bootgly proto generate|check` (--out, repeatable/pre-proto --include, --namespace, --dry-run, --check, full-component path/symlink/FIFO jails, atomic rollback, proto2/cycle/option/size refusals)',
   skip: function_exists('proc_open') === false,
   test: function () {
      $root = Temporaries::reserve('cli-proto-command');
      $bootglyBin = BOOTGLY_ROOT_BASE . '/bootgly';

      $env = getenv();
      $env['COLUMNS'] = '240';
      unset($env['AI_AGENT'], $env['BOOTGLY_TTY']);

      $plain = static fn (string $raw): string => (string) preg_replace('/\e\[[0-9;?]*[a-zA-Z]/', '', $raw);

      $write = static function (string $file, string $content): void {
         $parent = dirname($file);
         if (is_dir($parent) === false) {
            mkdir($parent, 0o775, true);
         }
         file_put_contents($file, $content);
      };

      $runRaw = static function (array $argv, string $cwd, array $extraEnv = []) use ($bootglyBin, $env): array {
         /** @var list<string> $argv */
         /** @var array<string,string> $extraEnv */
         $proc = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $bootglyBin, ...$argv],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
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

      $run = static fn (array $args, string $cwd, array $extraEnv = []): array => $runRaw(['proto', ...$args], $cwd, $extraEnv);

      try {
         // ! Multi-root fixture schemas
         $inc1 = "{$root}/inc1";
         $inc2 = "{$root}/inc2";
         $outside = "{$root}/outside";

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

         // # 1. `--help` advertises proto subcommand options
         [$helpCode, $helpOut] = $run(['--help'], $root);
         $helpClean = $plain($helpOut);
         yield assert(
            assertion: $helpCode === 0
               && str_contains($helpClean, '--out=<dir>')
               && str_contains($helpClean, '--include=<dir>')
               && str_contains($helpClean, '--namespace=<Ns>')
               && str_contains($helpClean, '--dry-run')
               && str_contains($helpClean, '--check'),
            description: '`bootgly proto --help` exits 0 and documents all flags'
         );

         // # 2. `proto check` with repeatable `--include` roots (relative paths, valid `./` & `//`, pre-`proto` flags, `--include=/`,
         //      and out-of-root colliding-basename synthetic `__entry__/` header without host parent directory leak)
         [$checkCode, $checkOut] = $run(['check', 'inc2/app.proto', '--include=inc1', '--include=inc2'], $root);
         [$dotSegCode] = $run(['check', 'inc1/./base.proto', '--include=inc1'], $root);
         [$doubleSlashCode] = $run(['check', 'inc1//base.proto', '--include=inc1'], $root);
         [$preProtoCode, $preProtoOut] = $runRaw(['--include=inc1', '--include=inc2', 'proto', 'check', 'inc2/app.proto'], $root);
         [$rootIncCode] = $run(['check', "{$inc1}/base.proto", '--include=/'], $root);

         // Out-of-root entry sharing basename `main.proto` with an included file (must NOT falsely trigger CircularImport,
         // and generated `// source:` must use synthetic `__entry__/main.proto` / `__entry_2__/main.proto` with zero host path leak!)
         $write("{$root}/entry_out/main.proto", "syntax = \"proto3\";\npackage entry_pkg;\nimport \"bridge.proto\";\nmessage EntryMsg { bridge_pkg.Bridge b = 1; }\n");
         $write("{$inc1}/bridge.proto", "syntax = \"proto3\";\npackage bridge_pkg;\nimport \"main.proto\";\nmessage Bridge { inc_main.Leaf l = 1; }\n");
         $write("{$inc1}/main.proto", "syntax = \"proto3\";\npackage inc_main;\nmessage Leaf { int32 id = 1; }\n");
         [$noFalseCycleCode, $noFalseCycleOut] = $run(['check', 'entry_out/main.proto', '--include=inc1'], $root);

         $dedupeOut1 = "{$root}/dedupe_out1";
         [$dedupeGen1] = $run(['generate', 'entry_out/main.proto', "--out={$dedupeOut1}", '--include=inc1'], $root);
         $dedupeSrc1 = is_file("{$dedupeOut1}/EntryPkg/EntryMsg.php") ? (string) file_get_contents("{$dedupeOut1}/EntryPkg/EntryMsg.php") : '';

         $write("{$inc1}/__entry__/main.proto", "syntax = \"proto3\";\npackage dummy_entry;\nmessage D {}\n");
         $dedupeOut2 = "{$root}/dedupe_out2";
         [$dedupeGen2] = $run(['generate', 'entry_out/main.proto', "--out={$dedupeOut2}", '--include=inc1'], $root);
         $dedupeSrc2 = is_file("{$dedupeOut2}/EntryPkg/EntryMsg.php") ? (string) file_get_contents("{$dedupeOut2}/EntryPkg/EntryMsg.php") : '';

         yield assert(
            assertion: $checkCode === 0 && str_contains($plain($checkOut), 'validated 2 proto3 schema file(s)')
               && $dotSegCode === 0
               && $doubleSlashCode === 0
               && $preProtoCode === 0 && str_contains($plain($preProtoOut), 'validated 2 proto3 schema file(s)')
               && $rootIncCode === 0
               && $noFalseCycleCode === 0 && str_contains($plain($noFalseCycleOut), 'validated 3 proto3 schema file(s)')
               && $dedupeGen1 === 0
               && str_contains($dedupeSrc1, '// source: __entry__/main.proto')
               && str_contains($dedupeSrc1, 'entry_out') === false
               && $dedupeGen2 === 0
               && str_contains($dedupeSrc2, '// source: __entry_2__/main.proto')
               && str_contains($dedupeSrc2, 'entry_out') === false,
            description: '`proto check/generate` supports relative paths, valid `./` & `//`, pre/post-`proto` `--include`, `--include=/`, and synthetic `__entry__/` dedupe with zero host-dir leak'
         );

         // # 3. `proto generate --dry-run`, `--check` on nonexistent `--out`, real generate, atomic update, zero .tmp leftovers
         $outDir = "{$root}/out";
         [$checkNonExistCode, $checkNonExistOut] = $run([
            'generate',
            'inc2/app.proto',
            '--out=out',
            '--include=inc1',
            '--include=inc2',
            '--check',
         ], $root);
         $dirAbsentAfterCheck = is_dir($outDir) === false;

         [$dryCode, $dryOut] = $run([
            'generate',
            'inc2/app.proto',
            '--out=out',
            '--include=inc1',
            '--include=inc2',
            '--dry-run',
         ], $root);
         $dirAbsentAfterDry = is_dir($outDir) === false;

         [$genCode, $genOut] = $run([
            'generate',
            'inc2/app.proto',
            '--out=out',
            '--include=inc1',
            '--include=inc2',
         ], $root);
         $pingFile = "{$outDir}/App/V1/Ping.php";
         $pingSource = is_file($pingFile) ? (string) file_get_contents($pingFile) : '';

         [$rerunCode, $rerunOut] = $run([
            'generate',
            'inc2/app.proto',
            '--out=out',
            '--include=inc1',
            '--include=inc2',
         ], $root);

         [$verifyOkCode, $verifyOkOut] = $run([
            'generate',
            'inc2/app.proto',
            '--out=out',
            '--include=inc1',
            '--include=inc2',
            '--check',
         ], $root);

         // Drift a file -> verify `--dry-run` reports update + unchanged, `--check` reports drift read-only, real generate overwrites cleanly with 0 `.tmp` leftovers
         file_put_contents($pingFile, "{$pingSource}// drifted\n");
         [$dryUpdCode, $dryUpdOut] = $run([
            'generate',
            'inc2/app.proto',
            '--out=out',
            '--include=inc1',
            '--include=inc2',
            '--dry-run',
         ], $root);
         [$driftCode, $driftOut] = $run([
            'generate',
            'inc2/app.proto',
            '--out=out',
            '--include=inc1',
            '--include=inc2',
            '--check',
         ], $root);
         $stillDrifted = str_contains((string) file_get_contents($pingFile), '// drifted');

         [$overwriteCode, $overwriteOut] = $run([
            'generate',
            'inc2/app.proto',
            '--out=out',
            '--include=inc1',
            '--include=inc2',
         ], $root);
         $leftoverTmps = glob("{$outDir}/App/V1/.bootgly-proto-*.tmp") ?: [];

         // Remove a file and verify `--check` reports missing without recreating
         unlink($pingFile);
         [$missingCode, $missingOut] = $run([
            'generate',
            'inc2/app.proto',
            '--out=out',
            '--include=inc1',
            '--include=inc2',
            '--check',
         ], $root);

         yield assert(
            assertion: $checkNonExistCode === 1 && str_contains($plain($checkNonExistOut), 'missing') && $dirAbsentAfterCheck
               && $dryCode === 0 && $dirAbsentAfterDry && str_contains($plain($dryOut), 'create') && str_contains($plain($dryOut), 'App/V1/Ping.php')
               && $genCode === 0 && str_contains($plain($genOut), 'Generated 5 file(s)')
               && str_contains($pingSource, 'Generated by Bootgly Protobuf compiler. DO NOT EDIT.')
               && str_contains($pingSource, 'Licensed under MIT') === false
               && str_contains($pingSource, 'Bootgly PHP Framework') === false
               && $rerunCode === 0 && str_contains($plain($rerunOut), '0 created, 0 updated, 5 unchanged')
               && $verifyOkCode === 0 && str_contains($plain($verifyOkOut), '5 generated file(s) up to date')
               && $dryUpdCode === 0 && str_contains($plain($dryUpdOut), '0 create, 1 update, 4 unchanged')
               && $driftCode === 1 && str_contains($plain($driftOut), 'drift') && $stillDrifted
               && $overwriteCode === 0 && str_contains($plain($overwriteOut), '0 created, 1 updated, 4 unchanged')
               && $leftoverTmps === []
               && $missingCode === 1 && str_contains($plain($missingOut), 'missing') && file_exists($pingFile) === false,
            description: '`generate`, `--dry-run`, `--check`, and atomic overwrite work end-to-end with 0 .tmp leftovers and no Bootgly license block'
         );

         // # 4. `--namespace=<Ns>` override
         $nsOut = "{$root}/out_ns";
         [$nsCode] = $run([
            'generate',
            "{$inc1}/base.proto",
            "--out={$nsOut}",
            '--namespace=Custom\\Proto',
         ], $root);
         yield assert(
            assertion: $nsCode === 0
               && is_file("{$nsOut}/Custom/Proto/Base.php")
               && str_contains((string) file_get_contents("{$nsOut}/Custom/Proto/Base.php"), 'namespace Custom\\Proto;'),
            description: '`--namespace` overrides the generated PHP namespace and PSR-4 path'
         );

         // # 5. Security path-jails: `--include` symlink escape, symlinked entry & symlinked entry-ancestors
         //      (`./inc1/sym_sub/secret.proto`, `other/../inc1/sym_sub/secret.proto`, with & without `--include`),
         //      `../` traversal, symlinked `--out` (`sym_out`, `sym_out/.`, `sym_out/new_sub`, `sym_out/existing_sub`,
         //      `TMPDIR=sym_out` bypass attempt, `--out=nonexistent_dir/../out`), non-directory `--out=regular_file/sub`
         //      (both `--dry-run` and real run -> exit 1, never 255), zero writes in `$outside`, and Phase-1 preflight
         //      symlink trap on the LAST sorted output (`Shared/V1/Base.php`) proving 0 partial writes!
         symlink("{$outside}/secret.proto", "{$inc1}/link_secret.proto");
         symlink($outside, "{$inc1}/sym_sub");
         mkdir("{$root}/other", 0o775, true);

         $write("{$inc2}/evil_link.proto", "syntax = \"proto3\";\nimport \"link_secret.proto\";\nmessage E {}\n");
         [$incLinkCode, $incLinkOut] = $run(['check', "{$inc2}/evil_link.proto", "--include={$inc1}", "--include={$inc2}"], $root);
         [$entrySymCode, $entrySymOut] = $run(['check', "{$inc1}/link_secret.proto", "--include={$inc1}"], $root);
         [$entrySubDotCode, $entrySubDotOut] = $run(['check', './inc1/sym_sub/secret.proto', '--include=inc1'], $root);
         [$entrySubDotDotCode, $entrySubDotDotOut] = $run(['check', 'other/../inc1/sym_sub/secret.proto', '--include=inc1'], $root);
         [$entrySubNoIncCode, $entrySubNoIncOut] = $run(['check', 'inc1/sym_sub/secret.proto'], $root);

         $write("{$inc2}/evil_dotdot.proto", "syntax = \"proto3\";\nimport \"../outside/secret.proto\";\nmessage E {}\n");
         [$dotdotCode, $dotdotOut] = $run(['check', "{$inc2}/evil_dotdot.proto", "--include={$inc2}"], $root);

         mkdir("{$outside}/existing_sub", 0o775, true);
         $symOut = "{$root}/sym_out";
         symlink($outside, $symOut);
         [$symOutCode, $symOutMsg] = $run(['generate', "{$inc1}/base.proto", "--out={$symOut}"], $root);
         [$symDotCode, $symDotMsg] = $run(['generate', "{$inc1}/base.proto", "--out={$symOut}/."], $root);
         [$symNewSubCode, $symNewSubMsg] = $run(['generate', "{$inc1}/base.proto", "--out={$symOut}/new_sub"], $root);
         [$symExistSubCode, $symExistSubMsg] = $run(['generate', "{$inc1}/base.proto", "--out={$symOut}/existing_sub"], $root);
         [$symTmpdirCode, $symTmpdirMsg] = $run(
            ['generate', "{$inc1}/base.proto", "--out={$symOut}/existing_sub"],
            $root,
            ['TMPDIR' => $symOut]
         );
         [$nonExistDotDotCode, $nonExistDotDotMsg] = $run(['generate', "{$inc1}/base.proto", '--out=nonexistent_dir/../out_via_dotdot'], $root);

         $outsideClean = (glob("{$outside}/*.php") ?: []) === []
            && is_dir("{$outside}/Shared") === false
            && is_dir("{$outside}/new_sub") === false
            && is_dir("{$outside}/existing_sub/Shared") === false
            && is_dir("{$root}/out_via_dotdot") === false;

         $regFile = "{$root}/regular_file";
         file_put_contents($regFile, 'not a dir');
         [$regDryCode, $regDryOut] = $run(['generate', "{$inc1}/base.proto", "--out={$regFile}/sub", '--dry-run'], $root);
         [$regRealCode, $regRealOut] = $run(['generate', "{$inc1}/base.proto", "--out={$regFile}/sub"], $root);

         // Last sorted file (`Shared/V1/Base.php` comes AFTER `App/V1/Ping.php`) is a symlink trap
         $trapOut = "{$root}/trap_out";
         mkdir("{$trapOut}/Shared/V1", 0o775, true);
         symlink("{$outside}/secret.proto", "{$trapOut}/Shared/V1/Base.php");
         [$trapCode, $trapOutText] = $run([
            'generate',
            "{$inc2}/app.proto",
            "--out={$trapOut}",
            "--include={$inc1}",
            "--include={$inc2}",
         ], $root);
         $trapAtomicZeroWrites = is_file("{$trapOut}/App/V1/Ping.php") === false;

         yield assert(
            assertion: $incLinkCode === 1 && str_contains($plain($incLinkOut), 'symlink')
               && $entrySymCode === 1 && str_contains($plain($entrySymOut), 'symlink')
               && $entrySubDotCode === 1 && str_contains($plain($entrySubDotOut), 'symlink')
               && $entrySubDotDotCode === 1 && str_contains($plain($entrySubDotDotOut), 'symlink')
               && $entrySubNoIncCode === 1 && str_contains($plain($entrySubNoIncOut), 'symlink')
               && $dotdotCode === 1 && str_contains($plain($dotdotOut), 'traversal')
               && $symOutCode === 1 && str_contains($plain($symOutMsg), 'symlink')
               && $symDotCode === 1 && str_contains($plain($symDotMsg), 'symlink')
               && $symNewSubCode === 1 && str_contains($plain($symNewSubMsg), 'symlink')
               && $symExistSubCode === 1 && str_contains($plain($symExistSubMsg), 'symlink')
               && $symTmpdirCode === 1 && str_contains($plain($symTmpdirMsg), 'symlink')
               && $nonExistDotDotCode === 1 && str_contains($plain($nonExistDotDotMsg), '..')
               && $outsideClean
               && $regDryCode === 1 && str_contains($plain($regDryOut), 'not a directory')
               && $regRealCode === 1 && str_contains($plain($regRealOut), 'not a directory')
               && $trapCode === 1 && str_contains($plain($trapOutText), 'symlink')
               && $trapAtomicZeroWrites,
            description: 'enforces full-component path/symlink jails on --include, entry (incl. ./, ../, no-include), --out (incl. /., /new_sub, /existing_sub, TMPDIR=sym_out, nonexistent/.., regular_file/sub) with 0 outside writes and atomic Phase-1 rollback'
         );

         // # 6. Non-regular FIFO refusal (entry `.proto` AND target inside `--out`, never hangs)
         if (function_exists('posix_mkfifo')) {
            $fifoEntry = "{$root}/pipe_entry.proto";
            $fifoOut = "{$root}/fifo_out";
            mkdir("{$fifoOut}/Shared/V1", 0o775, true);
            posix_mkfifo($fifoEntry, 0o600);
            posix_mkfifo("{$fifoOut}/Shared/V1/Base.php", 0o600);

            [$fifoEntryCode, $fifoEntryOut] = $run(['check', $fifoEntry], $root);
            [$fifoTargetCode, $fifoTargetOut] = $run(['generate', "{$inc1}/base.proto", "--out={$fifoOut}", '--check'], $root);

            yield assert(
               assertion: $fifoEntryCode === 1 && str_contains($plain($fifoEntryOut), 'regular file')
                  && $fifoTargetCode === 1 && str_contains($plain($fifoTargetOut), 'Non-regular'),
               description: 'refuses FIFO non-regular files at entry and --out targets immediately without blocking'
            );
         }

         // # 7. Oversize (> 1 MiB), circular import, proto2, combined --dry-run+--check, and CLI refusal branches
         $write("{$root}/oversize.proto", 'syntax = "proto3";' . str_repeat(' ', 1_048_600));
         [$overCode, $overOut] = $run(['check', "{$root}/oversize.proto"], $root);

         $write("{$root}/cyc_a.proto", "syntax = \"proto3\";\nimport \"cyc_b.proto\";\nmessage A {}\n");
         $write("{$root}/cyc_b.proto", "syntax = \"proto3\";\nimport \"cyc_a.proto\";\nmessage B {}\n");
         [$cycCode, $cycOut] = $run(['check', "{$root}/cyc_a.proto"], $root);

         $write("{$root}/legacy.proto", "syntax = \"proto2\";\nmessage Old { required int32 id = 1; }\n");
         [$p2Code, $p2Out] = $run(['check', "{$root}/legacy.proto"], $root);

         [$bothModesCode, $bothModesOut] = $run(['generate', "{$inc1}/base.proto", "--out={$root}/x", '--dry-run', '--check'], $root);
         [$unkFlagCode, $unkFlagOut] = $run(['check', "{$inc1}/base.proto", '--bogus'], $root);
         [$badCheckFlagCode, $badCheckFlagOut] = $run(['check', "{$inc1}/base.proto", "--out={$root}/nope"], $root);
         [$noOutCode, $noOutOut] = $run(['generate', "{$inc1}/base.proto"], $root);
         [$rootOutCode, $rootOutOut] = $run(['generate', "{$inc1}/base.proto", '--out=/'], $root);
         [$fileOutCode, $fileOutOut] = $run(['generate', "{$inc1}/base.proto", "--out={$regFile}"], $root);
         [$missingIncCode, $missingIncOut] = $run(['check', "{$inc1}/base.proto", "--include={$root}/does_not_exist"], $root);
         [$emptyIncCode, $emptyIncOut] = $run(['check', "{$inc1}/base.proto", '--include='], $root);
         [$emptyNsCode, $emptyNsOut] = $run(['generate', "{$inc1}/base.proto", "--out={$root}/x", '--namespace='], $root);
         [$extraGenArgCode, $extraGenArgOut] = $run(['generate', "{$inc1}/base.proto", 'extra.proto', "--out={$root}/x"], $root);
         [$extraChkArgCode, $extraChkArgOut] = $run(['check', "{$inc1}/base.proto", 'extra.proto'], $root);
         [$badSubCode, $badSubOut] = $run(['bogus'], $root);

         yield assert(
            assertion: $overCode === 1 && str_contains($plain($overOut), 'exceeds limit')
               && $cycCode === 1 && str_contains($plain($cycOut), 'Circular import')
               && $p2Code === 1 && str_contains($plain($p2Out), 'proto3')
               && $bothModesCode === 1 && str_contains($plain($bothModesOut), 'cannot be combined')
               && $unkFlagCode === 1 && str_contains($plain($unkFlagOut), '--bogus')
               && $badCheckFlagCode === 1 && str_contains($plain($badCheckFlagOut), '--out')
               && $noOutCode === 1 && str_contains($plain($noOutOut), '--out=<dir>')
               && $rootOutCode === 1 && str_contains($plain($rootOutOut), 'filesystem root')
               && $fileOutCode === 1 && str_contains($plain($fileOutOut), 'not a directory')
               && $missingIncCode === 1 && str_contains($plain($missingIncOut), 'Include directory not found')
               && $emptyIncCode === 1 && str_contains($plain($emptyIncOut), '--include=<dir>')
               && $emptyNsCode === 1 && str_contains($plain($emptyNsOut), '--namespace=<Ns>')
               && $extraGenArgCode === 1 && str_contains($plain($extraGenArgOut), 'Unexpected extra argument')
               && $extraChkArgCode === 1 && str_contains($plain($extraChkArgOut), 'Unexpected extra argument')
               && $badSubCode === 1 && str_contains($plain($badSubOut), 'Unknown subcommand'),
            description: 'refuses >1MiB files, circular imports, proto2, --dry-run+--check, --out=/, --out=<file>, missing/empty --include, empty --namespace, extra args, and unknown flags/subcommands with exact diagnostic messages'
         );
      }
      finally {
         remove_recursively($root);
      }
   }
);
