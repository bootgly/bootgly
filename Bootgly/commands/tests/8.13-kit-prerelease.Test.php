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


use function array_column;
use function array_diff;
use function assert;
use function bin2hex;
use function escapeshellarg;
use function exec;
use function file_put_contents;
use function getmypid;
use function is_array;
use function is_dir;
use function is_file;
use function is_link;
use function json_decode;
use function mkdir;
use function random_bytes;
use function rewind;
use function rmdir;
use function scandir;
use function str_contains;
use function str_repeat;
use function stream_get_contents;
use function sys_get_temp_dir;
use function unlink;
use ReflectionClass;
use ReflectionMethod;

use const Bootgly\CLI;
use Bootgly\ABI\Data\SemVer;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\CLI\Terminal\Output;


/**
 * Bare `kit upgrade` and `kit downgrade` respect the stable line:
 * - A kit on a stable release (or untagged) follows stable releases only and
 *   never jumps onto a newer pre-release tag;
 * - A kit on a pre-release follows its own line up to stable (and newer
 *   stables past it), never jumping onto another version's pre-release;
 * - A named release reaches any stable or pre-release tag in either direction;
 * - `kit list` keeps listing every release, pre-releases included.
 */

return new Test(
   description: '`kit upgrade` / `kit downgrade` keep stable kits on stable releases while pre-releases stay opt-in or line-scoped',
   test: function () {
      $base = sys_get_temp_dir() . '/bootgly-kit-prerelease-' . getmypid() . '-' . bin2hex(random_bytes(4));
      mkdir($base, 0775, true);
      $Erase = function (string $target) use (&$Erase): void {
         if (is_link($target) === true || is_file($target) === true) {
            unlink($target);

            return;
         }
         if (is_dir($target) === false) {
            return;
         }
         foreach (array_diff((array) scandir($target), ['.', '..']) as $entry) {
            $Erase("{$target}/{$entry}");
         }
         rmdir($target);
      };

      try {
         // # 1. Direct select() contract matrix (pure SemVer edge cases)
         $Kit = (new ReflectionClass(KitCommand::class))->newInstanceWithoutConstructor();
         $Select = new ReflectionMethod($Kit, 'select');
         $Build = static function (array $tags): array {
            $releases = [];
            foreach ($tags as $index => $tag) {
               $SemVer = SemVer::parse($tag);
               assert($SemVer !== null);
               $releases[$tag] = [
                  'SemVer' => $SemVer,
                  'commit' => str_repeat((string) ($index % 10), 40),
                  'annotated' => true,
               ];
            }

            return $releases;
         };
         $Stand = static function (null|string $tag, int $distance = 0): array {
            return [
               'tag' => $tag,
               'SemVer' => $tag === null ? null : SemVer::parse($tag),
               'commit' => str_repeat('a', 40),
               'distance' => $tag === null ? null : $distance,
               'source' => $tag === null ? null : ($distance > 0 ? 'describe' : 'tag'),
            ];
         };

         // ## Stable kit on v1.4.14 with v1.5.0-alpha.1 above → no-op on newest stable
         $res = $Select->invoke($Kit, $Build(['v1.5.0-alpha.1', 'v1.4.14']), $Stand('v1.4.14'), null, false);

         yield assert(
            assertion: isSet($res['noop']) === true && str_contains($res['noop'], 'newest stable release, @#cyan:v1.4.14@;'),
            description: 'a stable kit on v1.4.14 does not jump onto v1.5.0-alpha.1 on bare `kit upgrade`'
         );

         // ## Stable kit on v1.4.14 with v1.5.0-alpha.1 and v1.4.15 → picks v1.4.15
         $res = $Select->invoke($Kit, $Build(['v1.5.0-alpha.1', 'v1.4.15', 'v1.4.14']), $Stand('v1.4.14'), null, false);

         yield assert(
            assertion: ($res['target']['tag'] ?? null) === 'v1.4.15',
            description: 'a stable kit upgrades to the newest stable patch (v1.4.15), skipping v1.5.0-alpha.1'
         );

         // ## Untagged kit (SemVer === null) prefers newest stable when one exists, else falls back
         $resStable = $Select->invoke($Kit, $Build(['v1.5.0-alpha.1', 'v1.4.14']), $Stand(null), null, false);
         $resPreOnly = $Select->invoke($Kit, $Build(['v1.0.0-beta.2', 'v1.0.0-beta.1']), $Stand(null), null, false);

         yield assert(
            assertion: ($resStable['target']['tag'] ?? null) === 'v1.4.14'
               && ($resPreOnly['target']['tag'] ?? null) === 'v1.0.0-beta.2',
            description: 'an untagged kit picks the newest stable when available, and falls back to the newest pre-release on a pre-1.0 repo'
         );

         // ## Pre-release kit follows its own line (alpha.1 -> beta.1 -> rc.1 -> stable), never another version's pre-release
         $r1 = $Select->invoke($Kit, $Build(['v1.5.0-beta.1', 'v1.5.0-alpha.1', 'v1.4.15']), $Stand('v1.5.0-alpha.1'), null, false);
         $r2 = $Select->invoke($Kit, $Build(['v1.6.0-alpha.1', 'v1.5.0-beta.1', 'v1.5.0-alpha.1', 'v1.4.15']), $Stand('v1.5.0-alpha.1'), null, false);
         $r3 = $Select->invoke($Kit, $Build(['v1.6.0-alpha.1', 'v1.5.0-beta.1', 'v1.4.15']), $Stand('v1.5.0-beta.1'), null, false);
         $r4 = $Select->invoke($Kit, $Build(['v1.6.0-alpha.1', 'v1.5.0', 'v1.5.0-rc.1', 'v1.4.15']), $Stand('v1.5.0-rc.1'), null, false);
         $r5 = $Select->invoke($Kit, $Build(['v2.5.0-alpha.1', 'v1.5.1-alpha.1', 'v1.5.0-alpha.1', 'v1.4.15']), $Stand('v1.5.0-alpha.1'), null, false);

         yield assert(
            assertion: ($r1['target']['tag'] ?? null) === 'v1.5.0-beta.1'
               && ($r2['target']['tag'] ?? null) === 'v1.5.0-beta.1'
               && isSet($r3['noop']) === true && str_contains($r3['noop'], 'newest release of its line, @#cyan:v1.5.0-beta.1@;')
               && ($r4['target']['tag'] ?? null) === 'v1.5.0'
               && isSet($r5['noop']) === true && str_contains($r5['noop'], 'newest release of its line, @#cyan:v1.5.0-alpha.1@;'),
            description: 'a pre-release kit advances within its own (major, minor, patch) line up to stable and never jumps onto another major, minor or patch pre-release'
         );

         // ## Kit newer than every known release in its scope → no-op, never downgrades
         $n1 = $Select->invoke($Kit, $Build(['v1.6.0-alpha.1', 'v1.4.15']), $Stand('v1.5.0'), null, false);
         $n2 = $Select->invoke($Kit, $Build(['v1.4.15']), $Stand('v1.5.0'), null, false);
         $n3 = $Select->invoke($Kit, $Build(['v1.6.0-alpha.1', 'v1.5.0-alpha.1', 'v1.4.15']), $Stand('v1.5.0-alpha.2'), null, false);

         yield assert(
            assertion: isSet($n1['noop']) === true && str_contains($n1['noop'], 'newer than every stable release known')
               && isSet($n2['noop']) === true && str_contains($n2['noop'], 'newer than every release known')
               && isSet($n3['noop']) === true && str_contains($n3['noop'], 'newer than every release of its line known'),
            description: 'a kit newer than every known release in its scope reports a scoped no-op instead of downgrading'
         );

         // ## Stable kit on a repo whose remote advertises only pre-releases → no-op, never jumps
         $res = $Select->invoke($Kit, $Build(['v1.5.0-alpha.1']), $Stand('v1.4.15'), null, false);

         yield assert(
            assertion: isSet($res['noop']) === true && str_contains($res['noop'], 'No stable release is known'),
            description: 'a stable kit never jumps onto a pre-release even when no stable tag is advertised'
         );

         // ## Stable kit 1 commit past v1.4.15 with v1.5.0-alpha.1 above → returns to v1.4.15
         $res = $Select->invoke($Kit, $Build(['v1.5.0-alpha.1', 'v1.4.15']), $Stand('v1.4.15', distance: 1), null, false);

         yield assert(
            assertion: ($res['target']['tag'] ?? null) === 'v1.4.15',
            description: 'a stable kit sitting past the newest stable returns onto it instead of jumping to a pre-release'
         );

         // ## Downgrade: stable skips pre-releases and stops at earliest stable; pre-release steps one tag back
         $d1 = $Select->invoke($Kit, $Build(['v1.5.0', 'v1.5.0-rc.1', 'v1.5.0-alpha.1', 'v1.4.15']), $Stand('v1.5.0'), null, true);
         $d2 = $Select->invoke($Kit, $Build(['v1.5.0', 'v1.0.0', 'v1.0.0-beta.2', 'v1.0.0-beta.1']), $Stand('v1.0.0'), null, true);
         $d3 = $Select->invoke($Kit, $Build(['v1.5.0', 'v1.5.0-rc.1', 'v1.5.0-alpha.1', 'v1.4.15']), $Stand('v1.5.0-rc.1'), null, true);
         $d4 = $Select->invoke($Kit, $Build(['v1.5.0-alpha.1', 'v1.4.15']), $Stand('v1.5.0-alpha.1'), null, true);
         $d5 = $Select->invoke($Kit, $Build(['v1.1.0', 'v1.0.0']), $Stand('v1.0.0'), null, true);

         yield assert(
            assertion: ($d1['target']['tag'] ?? null) === 'v1.4.15'
               && isSet($d2['noop']) === true && str_contains($d2['noop'], 'earliest stable release')
               && ($d3['target']['tag'] ?? null) === 'v1.5.0-alpha.1'
               && ($d4['target']['tag'] ?? null) === 'v1.4.15'
               && isSet($d5['noop']) === true && str_contains($d5['noop'], 'earliest release')
               && str_contains($d5['noop'], 'earliest stable release') === false,
            description: 'bare `kit downgrade` steps stable kits across pre-releases (saying "earliest stable" only when earlier pre-releases exist), while pre-release kits step back one tag'
         );

         // # 2. End-to-end fixture with real git tags (stable + post-1.0 pre-release)
         $G = '-c user.name=Bootgly -c user.email=tests@bootgly.local -c commit.gpgsign=false -c tag.gpgsign=false -c protocol.file.allow=always';
         $Run = static function (string $directory, string $command) use ($G): string {
            $output = [];
            exec('git -C ' . escapeshellarg($directory) . " {$G} {$command} 2>/dev/null", $output);

            return $output[0] ?? '';
         };

         $framework = "{$base}/framework";
         mkdir("{$framework}/Bootgly/commands", 0775, true);
         $Run($framework, 'init --quiet -b main');
         $tags = ['v1.0.0-beta.1', 'v1.0.0', 'v1.1.0-alpha.1', 'v1.1.0', 'v1.2.0-alpha.1'];
         $shas = [];
         foreach ($tags as $tag) {
            file_put_contents("{$framework}/autoboot.php", "<?php // {$tag}\n");
            file_put_contents("{$framework}/Bootgly/commands/KitCommand.php", "<?php // {$tag}\n");
            $Run($framework, 'add autoboot.php Bootgly/commands/KitCommand.php');
            $Run($framework, "commit --quiet -m {$tag}");
            $shas[$tag] = $Run($framework, 'rev-parse HEAD');
            $Run($framework, "tag -a {$tag} -m {$tag}");
         }

         $canon = "{$base}/canon";
         mkdir($canon, 0775, true);
         $Run($canon, 'init --quiet -b main');
         file_put_contents("{$canon}/bootgly", "#!/usr/bin/env php\n<?php // launcher\n");
         file_put_contents("{$canon}/.gitignore", "/projects/\n/storage/\n");
         $Run($canon, 'add bootgly .gitignore');
         $Run($canon, 'submodule add --quiet ' . escapeshellarg($framework) . ' Bootgly');
         $commits = [];
         foreach ($tags as $tag) {
            $Run("{$canon}/Bootgly", "checkout --quiet {$shas[$tag]}");
            $Run($canon, 'add Bootgly');
            file_put_contents("{$canon}/README.md", "# Kit {$tag}\n");
            $Run($canon, 'add README.md');
            $Run($canon, 'commit --quiet -m ' . escapeshellarg("bump Bootgly to {$tag}"));
            $commits[$tag] = $Run($canon, 'rev-parse HEAD');
            $Run($canon, "tag -a {$tag} -m " . escapeshellarg("Release {$tag}"));
         }

         $kit = "{$base}/kit";
         exec('git -c protocol.file.allow=always clone --quiet '
            . escapeshellarg($canon) . ' ' . escapeshellarg($kit) . ' 2>/dev/null');
         $Run($kit, 'checkout --quiet refs/tags/v1.0.0');
         $Run($kit, 'submodule update --quiet --init Bootgly');
         mkdir("{$kit}/projects", 0775, true);
         mkdir("{$kit}/storage", 0775, true);

         $Command = new class ($kit, $canon) extends KitCommand {
            public function __construct (string $kit, string $repository)
            {
               parent::__construct();
               $this->kit = $kit;
               $this->repository = $repository;
            }

            protected function scan (): array
            {
               return [];
            }
         };
         $Probe = static function (array $arguments, array $options) use ($Command): array {
            $Host = new Output('php://memory');
            $Terminal = CLI->Terminal;
            $Restore = $Terminal->Output;
            $Terminal->Output = $Host;
            try {
               $ok = $Command->run($arguments, $options);
            }
            finally {
               $Terminal->Output = $Restore;
            }
            rewind($Host->stream);
            $document = json_decode((string) stream_get_contents($Host->stream), true);

            return [$ok, is_array($document) ? $document : []];
         };

         // ## E2E: kit list still lists v1.2.0-alpha.1 first
         [$ok, $doc] = $Probe(['list'], ['json' => true]);
         $listed = array_column($doc['releases'] ?? [], 'tag');

         yield assert(
            assertion: $ok === true && $listed === ['v1.2.0-alpha.1', 'v1.1.0', 'v1.1.0-alpha.1', 'v1.0.0', 'v1.0.0-beta.1'],
            description: '`kit list` continues listing every tag including pre-releases in SemVer order'
         );

         // ## E2E: bare upgrade from v1.0.0 lands on v1.1.0 (skips v1.2.0-alpha.1)
         [$ok, $doc] = $Probe(['upgrade'], ['json' => true, 'yes' => true]);

         yield assert(
            assertion: $ok === true && ($doc['status'] ?? null) === 'moved'
               && ($doc['target']['tag'] ?? null) === 'v1.1.0'
               && $Run($kit, 'rev-parse HEAD') === $commits['v1.1.0'],
            description: 'E2E bare `kit upgrade` from v1.0.0 lands on v1.1.0, skipping v1.2.0-alpha.1'
         );

         // ## E2E: bare upgrade again on v1.1.0 stays on v1.1.0 (no-op)
         [$ok, $doc] = $Probe(['upgrade'], ['json' => true, 'yes' => true]);

         yield assert(
            assertion: $ok === true && ($doc['status'] ?? null) === 'noop'
               && str_contains($doc['reason'] ?? '', 'newest stable release, v1.1.0')
               && $Run($kit, 'rev-parse HEAD') === $commits['v1.1.0'],
            description: 'E2E bare `kit upgrade` on v1.1.0 is a no-op despite v1.2.0-alpha.1 existing'
         );

         // ## E2E: bare downgrade from v1.1.0 skips v1.1.0-alpha.1 and lands on v1.0.0
         [$ok, $doc] = $Probe(['downgrade'], ['json' => true, 'yes' => true]);

         yield assert(
            assertion: $ok === true && ($doc['status'] ?? null) === 'moved'
               && ($doc['target']['tag'] ?? null) === 'v1.0.0'
               && $Run($kit, 'rev-parse HEAD') === $commits['v1.0.0'],
            description: 'E2E bare `kit downgrade` from v1.1.0 skips v1.1.0-alpha.1 and lands on v1.0.0'
         );

         // ## E2E: named upgrade reaches v1.2.0-alpha.1 explicitly
         [$ok, $doc] = $Probe(['upgrade', 'v1.2.0-alpha.1'], ['json' => true, 'yes' => true]);

         yield assert(
            assertion: $ok === true && ($doc['status'] ?? null) === 'moved'
               && ($doc['target']['tag'] ?? null) === 'v1.2.0-alpha.1'
               && $Run($kit, 'rev-parse HEAD') === $commits['v1.2.0-alpha.1'],
            description: 'E2E `kit upgrade v1.2.0-alpha.1` moves onto the named pre-release explicitly'
         );
      }
      finally {
         $Erase($base);
      }
   }
);
