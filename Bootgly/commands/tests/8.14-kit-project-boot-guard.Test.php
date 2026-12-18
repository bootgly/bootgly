<?php

namespace Bootgly\commands;


use const BOOTGLY_ROOT_BASE;
use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use function assert;
use function chmod;
use function copy;
use function escapeshellarg;
use function exec;
use function fclose;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function getenv;
use function implode;
use function is_dir;
use function is_file;
use function is_link;
use function is_resource;
use function json_encode;
use function link;
use function mkdir;
use function posix_geteuid;
use function preg_replace;
use function proc_close;
use function proc_open;
use function putenv;
use function readlink;
use function rewind;
use function rmdir;
use function str_contains;
use function stream_get_contents;
use function substr_count;
use function symlink;
use function unlink;
use function var_export;

use const Bootgly\CLI;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\CLI\Terminal\Output;
use Bootgly\CLI\UI\Components\Alert;


/**
 * `project <Name> boot` requires the kit itself to be booted first
 * (`KitCommand::validate()`): resources (registry, storage layout, and scripts/
 * on host checkouts — never scripts/ inside ephemeral Docker containers) plus
 * `.agents/` (kit-root bridge + `projects/.agents/`, with zero legacy
 * `projects/.claude/skills/` Bootgly links). Once the kit is ready, `project
 * <Name> boot` equips `projects/<Name>/` with `AGENTS.md`, gitignored physical
 * `.agents/` (synced on `kit boot --agents`), and its own git repository.
 */

return new Test(
   description: '`project <Name> boot` requires `kit boot` ready (host and Docker) and equips each booted project with AGENTS.md and gitignored physical .agents/',
   test: function () {
      $base = Temporaries::reserve('kit-project-boot-guard');
      $stamp = KitCommand::STAMP . ": do not edit. -->\n";
      $Skill = static fn (string $name, string $description): string
         => "---\nname: {$name}\ndescription: \"{$description}\"\n---\n" . KitCommand::STAMP . ": do not edit. -->\n\n{$description}\n";

      // ! Miniature framework templates
      $templates = "{$base}/templates";
      mkdir("{$templates}/Bootgly/commands/stubs", 0775, true);
      copy(BOOTGLY_ROOT_BASE . '/Bootgly/commands/stubs/Bootgly.projects.php', "{$templates}/Bootgly/commands/stubs/Bootgly.projects.php");
      copy(BOOTGLY_ROOT_BASE . '/Bootgly/commands/stubs/bootgly.Lint.php', "{$templates}/Bootgly/commands/stubs/bootgly.Lint.php");
      mkdir("{$templates}/scripts", 0775, true);
      file_put_contents("{$templates}/scripts/autoboot.php", "<?php return [];\n");
      mkdir("{$templates}/Bootgly/commands/templates/projects/.agents/rules", 0775, true);
      file_put_contents("{$templates}/Bootgly/commands/templates/projects/AGENTS.md", "{$stamp}\n# Rules\n\n@.agents/rules/Alpha.md\n");
      file_put_contents("{$templates}/Bootgly/commands/templates/projects/.agents/rules/Alpha.md", "# Alpha\n\n- **MUST** — alpha.\n");
      mkdir("{$templates}/Bootgly/commands/templates/projects/.agents/skills/bootgly-alpha", 0775, true);
      file_put_contents("{$templates}/Bootgly/commands/templates/projects/.agents/skills/bootgly-alpha/SKILL.md", $Skill('bootgly-alpha', 'Alpha.'));

      $BindKit = static function (string $kit, bool $container = false) use ($templates): KitCommand {
         return new class ($kit, $templates, $container) extends KitCommand {
            private bool $container;

            public function __construct (string $kit, string $templates, bool $container)
            {
               parent::__construct();
               $this->kit = $kit;
               $this->templates = $templates;
               $this->container = $container;
            }

            protected function check (): bool
            {
               return $this->container;
            }
         };
      };
      $BindProject = static function (string $kit, KitCommand $Kit): ProjectCommand {
         return new class ($kit, $Kit) extends ProjectCommand {
            public function __construct (string $kit, KitCommand $Kit)
            {
               parent::__construct();
               $this->base = "{$kit}/projects/";
               $this->Kit = $Kit;
            }
         };
      };
      $Capture = static function (callable $Run): array {
         $Host = new Output('php://memory');
         $Terminal = CLI->Terminal;
         $Restore = $Terminal->Output;
         $Terminal->Output = $Host;
         try {
            $result = $Run();
         }
         finally {
            $Terminal->Output = $Restore;
         }
         rewind($Host->stream);

         return [$result, (string) preg_replace('/\e\[[0-9;]*m/', '', (string) stream_get_contents($Host->stream))];
      };
      $Git = static function (string $dir, string $command): string {
         $output = [];
         exec('git -C ' . escapeshellarg($dir) . " {$command} 2>/dev/null", $output);

         return implode("\n", $output);
      };

      // ! Deterministic git identity
      $environment = [
         'GIT_CONFIG_GLOBAL' => getenv('GIT_CONFIG_GLOBAL'),
         'GIT_CONFIG_SYSTEM' => getenv('GIT_CONFIG_SYSTEM'),
         'GIT_CONFIG_NOSYSTEM' => getenv('GIT_CONFIG_NOSYSTEM'),
         'GIT_AUTHOR_NAME' => getenv('GIT_AUTHOR_NAME'),
         'GIT_AUTHOR_EMAIL' => getenv('GIT_AUTHOR_EMAIL'),
         'GIT_COMMITTER_NAME' => getenv('GIT_COMMITTER_NAME'),
         'GIT_COMMITTER_EMAIL' => getenv('GIT_COMMITTER_EMAIL'),
      ];
      $gitconfig = "{$base}/gitconfig";
      file_put_contents($gitconfig, "[user]\n\tname = Bootgly Test\n\temail = test@bootgly.local\n");
      putenv("GIT_CONFIG_GLOBAL={$gitconfig}");
      putenv('GIT_CONFIG_SYSTEM=/dev/null');
      putenv('GIT_CONFIG_NOSYSTEM=1');
      foreach (['GIT_AUTHOR_NAME', 'GIT_AUTHOR_EMAIL', 'GIT_COMMITTER_NAME', 'GIT_COMMITTER_EMAIL'] as $key) {
         putenv($key);
      }

      try {
         // # 1. Unbooted kit: `project Shop boot` refuses before touching disk or git
         $kit = "{$base}/kit";
         mkdir("{$kit}/projects/Shop", 0775, true);
         file_put_contents("{$kit}/projects/Shop/Shop.Project.php", "<?php\nreturn true;\n");
         $Kit = $BindKit($kit);
         $Project = $BindProject($kit, $Kit);

         [$ok, $out] = $Capture(static fn (): bool => $Project->boot(['Shop']));
         yield assert(
            assertion: $ok === false && str_contains($out, 'kit boot')
               && is_dir("{$kit}/projects/Shop/.git") === false
               && file_exists("{$kit}/projects/Shop/AGENTS.md") === false
               && file_exists("{$kit}/projects/Shop/.agents") === false,
            description: 'an unbooted kit refuses `project Shop boot` before creating .git, AGENTS.md or .agents/, got: ' . json_encode($out)
         );

         // # 2. Resources only (no `.agents` yet): refuses naming `kit boot --agents`
         [$bootOk] = $Capture(static fn (): bool => $Kit->run(['boot'], ['resources' => true]));
         [$ok, $out] = $Capture(static fn (): bool => $Project->boot(['Shop']));
         yield assert(
            assertion: $bootOk === true && $ok === false && str_contains($out, 'kit boot --agents')
               && is_dir("{$kit}/projects/Shop/.git") === false,
            description: 'a kit with resources only refuses `project Shop boot` and points to `kit boot --agents`, got: ' . json_encode($out)
         );

         // # 3. Legacy `projects/.claude/skills/bootgly-*` links: refuses until pruned
         [$bootOk] = $Capture(static fn (): bool => $Kit->run(['boot'], ['agents' => true]));
         mkdir("{$kit}/projects/.claude/skills", 0775, true);
         symlink('../../.agents/skills/bootgly-alpha', "{$kit}/projects/.claude/skills/bootgly-alpha");
         [$ok, $out] = $Capture(static fn (): bool => $Project->boot(['Shop']));
         yield assert(
            assertion: $bootOk === true && $ok === false && str_contains($out, 'projects/.claude') && str_contains($out, 'kit boot --agents')
               && is_dir("{$kit}/projects/Shop/.git") === false,
            description: 'legacy projects/.claude/skills/ Bootgly links block `project Shop boot` until `kit boot --agents` prunes them, got: ' . json_encode($out)
         );

         // # 4. Missing kit-root `<kit>/.agents`: refuses until restored
         $Capture(static fn (): bool => $Kit->run(['boot'], ['agents' => true]));
         unlink("{$kit}/.agents");
         [$ok, $out] = $Capture(static fn (): bool => $Project->boot(['Shop']));
         yield assert(
            assertion: $ok === false && str_contains($out, 'kit boot --agents')
               && is_dir("{$kit}/projects/Shop/.git") === false,
            description: 'a missing kit-root .agents link blocks `project Shop boot`, got: ' . json_encode($out)
         );

         // # 5. Fully booted kit: `project Shop boot` succeeds, equips physical `.agents/`
         //      and `AGENTS.md`, and commits cleanly with `.agents/` gitignored
         $Capture(static fn (): bool => $Kit->run(['boot'], ['agents' => true]));
         file_put_contents("{$kit}/projects/Bootgly.projects.php", "<?php\n\nreturn ['Shop' => ['interfaces' => ['CLI']]];\n");
         [$ok, $out] = $Capture(static fn (): bool => $Project->boot(['Shop']));
         $guide = (string) @file_get_contents("{$kit}/projects/Shop/AGENTS.md");
         yield assert(
            assertion: $ok === true
               && is_dir("{$kit}/projects/Shop/.git") === true
               && is_file("{$kit}/projects/Shop/AGENTS.md") === true
               && str_contains($guide, 'php ../../bootgly') && str_contains($guide, 'docker exec')
               && is_link("{$kit}/projects/Shop/.agents") === false && is_dir("{$kit}/projects/Shop/.agents/rules") === true
               && file_get_contents("{$kit}/projects/Shop/.agents/rules/Alpha.md") === file_get_contents("{$templates}/Bootgly/commands/templates/projects/.agents/rules/Alpha.md")
               && is_file("{$kit}/projects/Shop/.agents/skills/bootgly-alpha/SKILL.md") === true
               && $Git("{$kit}/projects/Shop", 'status --porcelain') === ''
               && $Git("{$kit}/projects/Shop", 'ls-files .agents') === ''
               && $Git("{$kit}/projects/Shop", 'ls-files AGENTS.md') === 'AGENTS.md',
            description: 'once kit boot is OK, `project Shop boot` equips AGENTS.md (local + Docker) and gitignored physical .agents/ with a clean initial commit, got: '
               . json_encode([$ok, $out, $Git("{$kit}/projects/Shop", 'status --porcelain')])
         );

         // # 6. Template update via `kit boot --agents` syncs booted project's `.agents/`
         //      without touching user's `AGENTS.md`, user skills, or git status
         mkdir("{$kit}/projects/Shop/.agents/skills/custom", 0775, true);
         file_put_contents("{$kit}/projects/Shop/.agents/skills/custom/SKILL.md", "custom\n");
         file_put_contents("{$kit}/projects/Shop/AGENTS.md", "{$guide}\n## Domain\n- Custom rule.\n");
         file_put_contents("{$templates}/Bootgly/commands/templates/projects/.agents/rules/Alpha.md", "# Alpha\n\n- **MUST** — alpha v2.\n");
         $Capture(static fn (): bool => $Kit->run(['boot'], ['agents' => true]));
         yield assert(
            assertion: file_get_contents("{$kit}/projects/Shop/.agents/rules/Alpha.md") === "# Alpha\n\n- **MUST** — alpha v2.\n"
               && file_get_contents("{$kit}/projects/Shop/.agents/skills/custom/SKILL.md") === "custom\n"
               && str_contains((string) file_get_contents("{$kit}/projects/Shop/AGENTS.md"), '## Domain') === true,
            description: '`kit boot --agents` refreshes booted projects\' physical .agents/ mirrors while preserving user AGENTS.md and user skills'
         );

         // # 7. Nested project under an already-booted parent shares parent's `.agents/`
         mkdir("{$kit}/projects/Shop/API", 0775, true);
         file_put_contents("{$kit}/projects/Shop/API/API.Project.php", "<?php\nreturn true;\n");
         [$ok] = $Capture(static fn (): bool => $Project->boot(['Shop/API']));
         yield assert(
            assertion: $ok === true && is_dir("{$kit}/projects/Shop/API/.git") === false
               && file_exists("{$kit}/projects/Shop/API/.agents") === false,
            description: 'a nested project inside a booted parent repository shares the parent\'s .git and .agents/'
         );

         // # 8. Already-versioned imported repo: ignores `.agents/` via `.git/info/exclude`
         //      so tracked `.gitignore` stays unmodified
         mkdir("{$kit}/projects/Imported", 0775, true);
         file_put_contents("{$kit}/projects/Imported/Imported.Project.php", "<?php\nreturn true;\n");
         file_put_contents("{$kit}/projects/Imported/.gitignore", "/vendor/\n");
         file_put_contents("{$kit}/projects/Imported/AGENTS.md", "# Existing project guide\n");
         exec('git -C ' . escapeshellarg("{$kit}/projects/Imported") . ' init --quiet 2>/dev/null');
         exec('git -C ' . escapeshellarg("{$kit}/projects/Imported") . ' add . 2>/dev/null');
         exec('git -C ' . escapeshellarg("{$kit}/projects/Imported") . ' -c commit.gpgsign=false commit --quiet -m "init" 2>/dev/null');
         [$ok] = $Capture(static fn (): bool => $Project->boot(['Imported']));
         yield assert(
            assertion: $ok === true
               && file_get_contents("{$kit}/projects/Imported/.gitignore") === "/vendor/\n"
               && file_get_contents("{$kit}/projects/Imported/AGENTS.md") === "# Existing project guide\n"
               && is_file("{$kit}/projects/Imported/.agents/rules/Alpha.md") === true
               && str_contains((string) file_get_contents("{$kit}/projects/Imported/.git/info/exclude"), '/.agents/') === true
               && $Git("{$kit}/projects/Imported", 'status --porcelain') === '',
            description: 'booting an already-versioned repo keeps its tracked .gitignore and AGENTS.md clean and ignores .agents/ via .git/info/exclude, got: '
               . json_encode($Git("{$kit}/projects/Imported", 'status --porcelain'))
         );

         // # 9. Docker ephemeral container (`--rm`): `scripts/` is not a volume, so
         //      `validate()` and `project <Name> boot` pass without `scripts/` inside a container
         //      while still refusing on a host checkout
         $dockerKit = "{$base}/docker-kit";
         mkdir("{$dockerKit}/projects/App", 0775, true);
         file_put_contents("{$dockerKit}/projects/App/App.Project.php", "<?php\nreturn true;\n");
         $HostKit = $BindKit($dockerKit, container: false);
         $Capture(static fn (): bool => $HostKit->run(['boot']));
         // ! Simulate ephemeral container over persisted volumes: remove `scripts/`
         unlink("{$dockerKit}/scripts/autoboot.php");
         rmdir("{$dockerKit}/scripts");
         $ContainerKit = $BindKit($dockerKit, container: true);
         [$hostValid] = $Capture(static fn (): bool => $HostKit->validate(new Alert(CLI->Terminal->Output)));
         [$containerValid] = $Capture(static fn (): bool => $ContainerKit->validate(new Alert(CLI->Terminal->Output)));
         [$bootContainer] = $Capture(static fn (): bool => $BindProject($dockerKit, $ContainerKit)->boot(['App']));
         yield assert(
            assertion: $hostValid === false && $containerValid === true && $bootContainer === true
               && is_file("{$dockerKit}/projects/App/.agents/rules/Alpha.md") === true
               && is_dir("{$dockerKit}/projects/App/.git") === true
               && is_link("{$dockerKit}/.agents") === true && readlink("{$dockerKit}/.agents") === 'projects/.agents',
            description: 'inside a Docker container without scripts/, validate() and `project App boot` succeed over persisted volumes while host checkouts still require scripts/'
         );

         // # 10. User-owned unstamped projects/AGENTS.md: never traps `validate()`
         $custom = "{$base}/custom-kit";
         mkdir("{$custom}/projects", 0775, true);
         file_put_contents("{$custom}/projects/AGENTS.md", "# Custom rules\n");
         $CustomKit = $BindKit($custom);
         $Capture(static fn (): bool => $CustomKit->run(['boot']));
         yield assert(
            assertion: $CustomKit->validate() === true,
            description: 'a kit whose user deliberately replaced projects/AGENTS.md (with no legacy .claude links) is accepted by validate()'
         );

         // # 11. S1 — `distribute()` never executes PHP in `Bootgly.projects.php`
         //       and survives malformed syntax without crashing
         $sentinel = "{$base}/distribute-pwned";
         file_put_contents(
            "{$kit}/projects/Bootgly.projects.php",
            "<?php\nfile_put_contents(" . var_export($sentinel, true) . ", 'pwned');\nreturn ['Shop' => ['interfaces' => ['CLI']]];\n"
         );
         file_put_contents("{$templates}/Bootgly/commands/templates/projects/.agents/rules/Alpha.md", "# Alpha\n\n- **MUST** — alpha v3.\n");
         [$ok] = $Capture(static fn (): bool => $Kit->run(['boot'], ['agents' => true]));
         yield assert(
            assertion: $ok === true
               && file_exists($sentinel) === false
               && file_get_contents("{$kit}/projects/Shop/.agents/rules/Alpha.md") === "# Alpha\n\n- **MUST** — alpha v3.\n",
            description: '`kit boot --agents` parses Bootgly.projects.php via tokens without executing PHP and still refreshes equipped projects'
         );
         file_put_contents("{$kit}/projects/Bootgly.projects.php", "<?php\nreturn [ 'broken' =>\n");
         [$ok] = $Capture(static fn (): bool => $Kit->run(['boot'], ['agents' => true]));
         yield assert(
            assertion: $ok === true,
            description: 'a malformed Bootgly.projects.php never crashes `kit boot --agents`'
         );
         file_put_contents("{$kit}/projects/Bootgly.projects.php", "<?php\n\nreturn ['Shop' => ['interfaces' => ['CLI']]];\n");

         // # 12. S2 — Intermediate symlink traversal (`projects/Group -> /outside`)
         //       is refused by `project boot`, `KitCommand::equip()` and `distribute()`
         $escapeOutside = "{$base}/escape-outside";
         mkdir("{$escapeOutside}/Evil/.agents/rules", 0775, true);
         file_put_contents("{$escapeOutside}/Evil/Evil.Project.php", "<?php\nreturn true;\n");
         file_put_contents("{$escapeOutside}/Evil/.agents/.bootgly", "{$stamp}");
         file_put_contents("{$escapeOutside}/Evil/.agents/rules/Alpha.md", "outside\n");
         symlink($escapeOutside, "{$kit}/projects/Escape");
         file_put_contents(
            "{$kit}/projects/Bootgly.projects.php",
            "<?php\n\nreturn ['Shop' => ['interfaces' => ['CLI']], 'Escape/Evil' => ['interfaces' => ['CLI']]];\n"
         );
         [$bootEscape, $escapeOut] = $Capture(static fn (): bool => $Project->boot(['Escape/Evil']));
         $equipEscape = $Kit->equip("{$kit}/projects/Escape/Evil");
         $Capture(static fn (): bool => $Kit->run(['boot'], ['agents' => true]));
         yield assert(
            assertion: $bootEscape === false && str_contains($escapeOut, 'symbolic link')
               && $equipEscape === false
               && file_get_contents("{$escapeOutside}/Evil/.agents/rules/Alpha.md") === "outside\n"
               && is_dir("{$escapeOutside}/Evil/.git") === false
               && file_exists("{$escapeOutside}/Evil/AGENTS.md") === false,
            description: 'intermediate symlink traversal under projects/ is refused by project boot, equip() and distribute(), got: ' . json_encode($escapeOut)
         );
         unlink("{$kit}/projects/Escape");

         // # 13. C2 — Pre-1.5 / `projects import` repo with `.git/` and NO `.agents/.bootgly`
         //       is NOT dirtied by `kit boot --agents`
         mkdir("{$kit}/projects/Legacy", 0775, true);
         file_put_contents("{$kit}/projects/Legacy/Legacy.Project.php", "<?php\nreturn true;\n");
         exec('git -C ' . escapeshellarg("{$kit}/projects/Legacy") . ' init --quiet 2>/dev/null');
         exec('git -C ' . escapeshellarg("{$kit}/projects/Legacy") . ' add . 2>/dev/null');
         exec('git -C ' . escapeshellarg("{$kit}/projects/Legacy") . ' -c commit.gpgsign=false commit --quiet -m "init" 2>/dev/null');
         file_put_contents(
            "{$kit}/projects/Bootgly.projects.php",
            "<?php\n\nreturn ['Shop' => ['interfaces' => ['CLI']], 'Legacy' => ['interfaces' => ['CLI']]];\n"
         );
         $Capture(static fn (): bool => $Kit->run(['boot'], ['agents' => true]));
         yield assert(
            assertion: file_exists("{$kit}/projects/Legacy/.agents") === false
               && $Git("{$kit}/projects/Legacy", 'status --porcelain') === '',
            description: '`kit boot --agents` does not drop an un-ignored .agents/ into a pre-1.5 or imported git repo lacking .agents/.bootgly'
         );

         // # 14. S3 + C5 + T1 — `shield()` refuses symlinks, hardlinks and unreadable files
         //       (never truncating or writing through, and skipping `.agents/`/`AGENTS.md`),
         //       while cleanly appending to an existing regular `.gitignore`
         $victim = "{$base}/shield-victim.txt";
         file_put_contents($victim, "secret\n");
         mkdir("{$kit}/projects/SymIgnore", 0775, true);
         file_put_contents("{$kit}/projects/SymIgnore/SymIgnore.Project.php", "<?php\nreturn true;\n");
         symlink($victim, "{$kit}/projects/SymIgnore/.gitignore");
         [$ok, $symOut] = $Capture(static fn (): bool => $Project->boot(['SymIgnore']));
         yield assert(
            assertion: $ok === true
               && file_get_contents($victim) === "secret\n"
               && file_exists("{$kit}/projects/SymIgnore/.agents") === false
               && file_exists("{$kit}/projects/SymIgnore/AGENTS.md") === false
               && str_contains($symOut, 'Agent mirror skipped'),
            description: 'a symlinked .gitignore is never written through and skips equipping .agents/ and AGENTS.md, got: ' . json_encode($symOut)
         );

         $hardVictim = "{$base}/hard-victim.txt";
         file_put_contents($hardVictim, "/vendor/\n");
         mkdir("{$kit}/projects/HardIgnore", 0775, true);
         file_put_contents("{$kit}/projects/HardIgnore/HardIgnore.Project.php", "<?php\nreturn true;\n");
         link($hardVictim, "{$kit}/projects/HardIgnore/.gitignore");
         [$ok, $hardOut] = $Capture(static fn (): bool => $Project->boot(['HardIgnore']));
         yield assert(
            assertion: $ok === true
               && file_get_contents($hardVictim) === "/vendor/\n"
               && file_exists("{$kit}/projects/HardIgnore/.agents") === false
               && file_exists("{$kit}/projects/HardIgnore/AGENTS.md") === false
               && str_contains($hardOut, 'Agent mirror skipped'),
            description: 'a hardlinked .gitignore (nlink > 1) is never overwritten in place and skips equipping .agents/, got: ' . json_encode($hardOut)
         );

         // @ Existing regular `.gitignore` without trailing newline: appended cleanly (T1)
         mkdir("{$kit}/projects/AppendIgnore", 0775, true);
         file_put_contents("{$kit}/projects/AppendIgnore/AppendIgnore.Project.php", "<?php\nreturn true;\n");
         file_put_contents("{$kit}/projects/AppendIgnore/.gitignore", "/vendor/");
         [$ok] = $Capture(static fn (): bool => $Project->boot(['AppendIgnore']));
         $appended = (string) file_get_contents("{$kit}/projects/AppendIgnore/.gitignore");
         yield assert(
            assertion: $ok === true
               && str_contains($appended, "/vendor/\n")
               && str_contains($appended, '/.agents/')
               && str_contains($appended, '*.local.md')
               && str_contains($appended, '*.override.md')
               && is_file("{$kit}/projects/AppendIgnore/.agents/rules/Alpha.md") === true
               && is_file("{$kit}/projects/AppendIgnore/AGENTS.md") === true
               && $Git("{$kit}/projects/AppendIgnore", 'status --porcelain') === '',
            description: 'booting an unversioned project with an existing .gitignore appends the ignore block cleanly and keeps git status clean'
         );

         // @ Symlinked and hardlinked `.git/info/exclude` on already-versioned repos (S3)
         $excludeVictim = "{$base}/exclude-victim.txt";
         file_put_contents($excludeVictim, "keep-exclude\n");
         mkdir("{$kit}/projects/SymExclude", 0775, true);
         file_put_contents("{$kit}/projects/SymExclude/SymExclude.Project.php", "<?php\nreturn true;\n");
         exec('git -C ' . escapeshellarg("{$kit}/projects/SymExclude") . ' init --quiet 2>/dev/null');
         exec('git -C ' . escapeshellarg("{$kit}/projects/SymExclude") . ' add . 2>/dev/null');
         exec('git -C ' . escapeshellarg("{$kit}/projects/SymExclude") . ' -c commit.gpgsign=false commit --quiet -m "init" 2>/dev/null');
         @unlink("{$kit}/projects/SymExclude/.git/info/exclude");
         symlink($excludeVictim, "{$kit}/projects/SymExclude/.git/info/exclude");
         [$ok, $exOut] = $Capture(static fn (): bool => $Project->boot(['SymExclude']));
         yield assert(
            assertion: $ok === true
               && file_get_contents($excludeVictim) === "keep-exclude\n"
               && file_exists("{$kit}/projects/SymExclude/.agents") === false
               && file_exists("{$kit}/projects/SymExclude/AGENTS.md") === false
               && str_contains($exOut, 'git repository already exists'),
            description: 'a symlinked .git/info/exclude is never overwritten, skips equipping .agents/, and notes the existing git repository, got: ' . json_encode($exOut)
         );

         $hardExcludeVictim = "{$base}/hard-exclude-victim.txt";
         file_put_contents($hardExcludeVictim, "keep-hard-exclude\n");
         mkdir("{$kit}/projects/HardExclude", 0775, true);
         file_put_contents("{$kit}/projects/HardExclude/HardExclude.Project.php", "<?php\nreturn true;\n");
         exec('git -C ' . escapeshellarg("{$kit}/projects/HardExclude") . ' init --quiet 2>/dev/null');
         exec('git -C ' . escapeshellarg("{$kit}/projects/HardExclude") . ' add . 2>/dev/null');
         exec('git -C ' . escapeshellarg("{$kit}/projects/HardExclude") . ' -c commit.gpgsign=false commit --quiet -m "init" 2>/dev/null');
         @unlink("{$kit}/projects/HardExclude/.git/info/exclude");
         link($hardExcludeVictim, "{$kit}/projects/HardExclude/.git/info/exclude");
         [$ok, $hardExOut] = $Capture(static fn (): bool => $Project->boot(['HardExclude']));
         yield assert(
            assertion: $ok === true
               && file_get_contents($hardExcludeVictim) === "keep-hard-exclude\n"
               && file_exists("{$kit}/projects/HardExclude/.agents") === false
               && file_exists("{$kit}/projects/HardExclude/AGENTS.md") === false
               && str_contains($hardExOut, 'Agent mirror skipped'),
            description: 'a hardlinked .git/info/exclude (nlink > 1) is never overwritten in place and skips equipping .agents/, got: ' . json_encode($hardExOut)
         );

         // @ Unreadable `.gitignore` is never truncated (S3, non-root only)
         if (function_exists('posix_geteuid') === false || posix_geteuid() !== 0) {
            mkdir("{$kit}/projects/UnreadableIgnore", 0775, true);
            file_put_contents("{$kit}/projects/UnreadableIgnore/UnreadableIgnore.Project.php", "<?php\nreturn true;\n");
            file_put_contents("{$kit}/projects/UnreadableIgnore/.gitignore", "/secret-rule/\n");
            chmod("{$kit}/projects/UnreadableIgnore/.gitignore", 0000);
            try {
               [$ok] = $Capture(static fn (): bool => $Project->boot(['UnreadableIgnore']));
            }
            finally {
               chmod("{$kit}/projects/UnreadableIgnore/.gitignore", 0644);
            }
            yield assert(
               assertion: $ok === true
                  && file_get_contents("{$kit}/projects/UnreadableIgnore/.gitignore") === "/secret-rule/\n"
                  && file_exists("{$kit}/projects/UnreadableIgnore/.agents") === false,
               description: 'an unreadable .gitignore is never truncated on read failure and skips equipping .agents/'
            );
         }

         // # 15. C5 + C6 + T1 — User-owned project `.agents/`, failed first-time `equip()`
         //       leaves no empty lockout dir, stale skill removal, and `validate()` drift/storage checks
         mkdir("{$kit}/projects/UserAgents/.agents", 0775, true);
         file_put_contents("{$kit}/projects/UserAgents/UserAgents.Project.php", "<?php\nreturn true;\n");
         file_put_contents("{$kit}/projects/UserAgents/.agents/custom.md", "user\n");
         [$ok, $uaOut] = $Capture(static fn (): bool => $Project->boot(['UserAgents']));
         yield assert(
            assertion: $ok === true
               && file_get_contents("{$kit}/projects/UserAgents/.agents/custom.md") === "user\n"
               && file_exists("{$kit}/projects/UserAgents/.agents/rules") === false
               && file_exists("{$kit}/projects/UserAgents/AGENTS.md") === false
               && str_contains($uaOut, 'Agent guide skipped'),
            description: 'a user-owned project .agents/ (no .bootgly marker) is preserved and AGENTS.md is not placed without Bootgly rules, got: ' . json_encode($uaOut)
         );

         // @ Failed first-time equip() (e.g. broken source rules) leaves no empty `.agents/` lockout (C6)
         mkdir("{$kit}/projects/Retryable", 0775, true);
         $brokenSource = "{$base}/broken-source";
         mkdir($brokenSource, 0775, true);
         file_put_contents("{$brokenSource}/AGENTS.md", "{$stamp}\n");
         $firstTry = $Kit->equip("{$kit}/projects/Retryable", $brokenSource, []);
         $afterFailAbsent = file_exists("{$kit}/projects/Retryable/.agents") === false;
         $retryOk = $Kit->equip("{$kit}/projects/Retryable");
         yield assert(
            assertion: $firstTry === false && $afterFailAbsent === true
               && $retryOk === true && is_file("{$kit}/projects/Retryable/.agents/rules/Alpha.md") === true,
            description: 'a failed first-time equip() leaves no empty .agents/ directory behind, so retrying succeeds cleanly'
         );

         // @ Stale stamped skill in a project's `.agents/skills/` is removed on sync (T1)
         mkdir("{$kit}/projects/Shop/.agents/skills/bootgly-retired", 0775, true);
         file_put_contents("{$kit}/projects/Shop/.agents/skills/bootgly-retired/SKILL.md", $Skill('bootgly-retired', 'Retired.'));
         $Kit->equip("{$kit}/projects/Shop");
         yield assert(
            assertion: file_exists("{$kit}/projects/Shop/.agents/skills/bootgly-retired") === false
               && file_get_contents("{$kit}/projects/Shop/.agents/skills/custom/SKILL.md") === "custom\n",
            description: 'equip() removes stale stamped bootgly-* skills from a project while keeping custom user skills'
         );

         // @ Missing storage subdir & template drift fail `validate()`, and `kit boot` heals both (C1 + T1)
         rmdir("{$kit}/storage/queues");
         $missingStorage = $Kit->validate();
         $Capture(static fn (): bool => $Kit->run(['boot'], ['resources' => true]));
         $healedStorage = $Kit->validate();
         file_put_contents("{$templates}/Bootgly/commands/templates/projects/.agents/rules/Alpha.md", "# Alpha\n\n- **MUST** — alpha v4.\n");
         $drifted = $Kit->validate();
         $Capture(static fn (): bool => $Kit->run(['boot'], ['agents' => true]));
         $syncedAgain = $Kit->validate();
         yield assert(
            assertion: $missingStorage === false && $healedStorage === true && $drifted === false && $syncedAgain === true,
            description: 'validate() catches a missing storage subdir and template drift, and `kit boot` heals both'
         );

         // # 16. C3 — User-owned `<kit>/.agents` (file or link) and read-only container root
         //       do not deadlock `validate()`, while an unwritable host root fails `kit boot --agents`
         $userLinkKit = "{$base}/user-link-kit";
         mkdir($userLinkKit, 0775, true);
         file_put_contents("{$userLinkKit}/.agents", "my-file\n");
         $UserLinkKit = $BindKit($userLinkKit);
         [$ok] = $Capture(static fn (): bool => $UserLinkKit->run(['boot']));
         yield assert(
            assertion: $ok === true && $UserLinkKit->validate() === true
               && file_get_contents("{$userLinkKit}/.agents") === "my-file\n",
            description: 'a user-owned file at <kit>/.agents is respected by link() and accepted by validate() without deadlocking'
         );

         if (function_exists('posix_geteuid') === false || posix_geteuid() !== 0) {
            $roRoot = "{$base}/ro-root";
            mkdir("{$roRoot}/projects", 0775, true);
            $Capture(static fn (): bool => $BindKit($roRoot)->run(['boot']));
            unlink("{$roRoot}/.agents");
            chmod($roRoot, 0555);
            try {
               [$hostLinkFail, $hostLinkOut] = $Capture(static fn (): bool => $BindKit($roRoot, container: false)->run(['boot'], ['agents' => true]));
               $hostInvalid = $BindKit($roRoot, container: false)->validate();
               [$containerLinkOk] = $Capture(static fn (): bool => $BindKit($roRoot, container: true)->run(['boot'], ['agents' => true]));
               $containerValidRo = $BindKit($roRoot, container: true)->validate();
            }
            finally {
               chmod($roRoot, 0775);
            }
            yield assert(
               assertion: $hostLinkFail === false && str_contains($hostLinkOut, 'Could not create .agents link')
                  && $hostInvalid === false
                  && $containerLinkOk === true && $containerValidRo === true,
               description: 'an unwritable kit root fails `kit boot --agents` on host checkouts while staying advisory inside read-only container roots, got: ' . json_encode($hostLinkOut)
            );
         }

         // # 17. C4 + T1 + C8 — `projects create` subprocesses: `--no-git` and nested `App/API`
         //       receive no dangling `AGENTS.md`; `prepare()` auto-heals missing `<kit>/.agents`;
         //       broken kit boot causes `projects create` to report unbooted and exit non-zero
         $subKit = Temporaries::reserve('kit-project-create-c4');
         file_put_contents(
            "{$subKit}/bootgly",
            "<?php\n"
               . "define('BOOTGLY_WORKING_BASE', __DIR__);\n"
               . "define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);\n"
               . "(include '" . BOOTGLY_ROOT_DIR . "autoboot.php') || exit(1);\n"
         );
         $RunSub = static function (array $args) use ($subKit): array {
            $env = getenv();
            $env['AI_AGENT'] = '1';
            $process = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', "{$subKit}/bootgly", ...$args],
               [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $pipes,
               $subKit,
               $env
            );
            if (is_resource($process) === false) {
               return [-1, ''];
            }
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($process);

            return [$status, (string) preg_replace('/\e\[[0-9;]*m/', '', $stdout . $stderr)];
         };

         [$plainStatus] = $RunSub(['projects', 'create', 'Plain', '--yes', '--platform=none', '--interfaces=CLI', '--no-git']);
         [$appStatus] = $RunSub(['projects', 'create', 'App', '--yes', '--platform=none', '--interfaces=CLI']);
         // ! Remove `<kit>/.agents` before creating nested `App/API` — `prepare()` must heal it
         unlink("{$subKit}/.agents");
         [$nestedStatus] = $RunSub(['projects', 'create', 'App/API', '--yes', '--platform=none', '--interfaces=CLI']);
         yield assert(
            assertion: $plainStatus === 0
               && file_exists("{$subKit}/projects/Plain/AGENTS.md") === false
               && file_exists("{$subKit}/projects/Plain/.agents") === false
               && $appStatus === 0
               && is_file("{$subKit}/projects/App/AGENTS.md") === true
               && is_dir("{$subKit}/projects/App/.agents/rules") === true
               && $nestedStatus === 0
               && is_link("{$subKit}/.agents") === true
               && file_exists("{$subKit}/projects/App/API/AGENTS.md") === false
               && file_exists("{$subKit}/projects/App/API/.agents") === false,
            description: '--no-git and nested App/API projects receive no dangling AGENTS.md, while booted App gets AGENTS.md + .agents/ and prepare() heals missing <kit>/.agents'
         );

         // @ C8: when kit boot cannot finish (drifted rules under read-only `projects/.agents`,
         //   so advisory `lay()` fails during `prepare()` on both host and container),
         //   `projects create` reports unbooted and exits non-zero instead of claiming Success
         if (function_exists('posix_geteuid') === false || posix_geteuid() !== 0) {
            file_put_contents("{$subKit}/projects/.agents/rules/Architecture_principles.md", "# drifted\n");
            chmod("{$subKit}/projects/.agents", 0555);
            try {
               [$unbootedStatus, $unbootedOut] = $RunSub(['projects', 'create', 'Broken', '--yes', '--platform=none', '--interfaces=CLI']);
            }
            finally {
               chmod("{$subKit}/projects/.agents", 0775);
            }
            yield assert(
               assertion: $unbootedStatus !== 0
                  && str_contains($unbootedOut, 'created unbooted') === true
                  && str_contains($unbootedOut, 'Project Broken created!') === false,
               description: 'when project boot is refused after scaffold generation, `projects create` reports created unbooted and exits non-zero, got: '
                  . json_encode([$unbootedStatus, $unbootedOut])
            );
         }

         // # 18. S7 — Symlinked `.git` at project or ancestor project is refused
         //       before touching disk or running `git init`
         $gitTarget = "{$base}/git-symlink-target";
         mkdir($gitTarget, 0775, true);
         mkdir("{$kit}/projects/SymGit", 0775, true);
         file_put_contents("{$kit}/projects/SymGit/SymGit.Project.php", "<?php\nreturn true;\n");
         symlink($gitTarget, "{$kit}/projects/SymGit/.git");
         [$symGitOk, $symGitOut] = $Capture(static fn (): bool => $Project->boot(['SymGit']));

         mkdir("{$kit}/projects/ParentSymGit/Child", 0775, true);
         file_put_contents("{$kit}/projects/ParentSymGit/Child/Child.Project.php", "<?php\nreturn true;\n");
         symlink($gitTarget, "{$kit}/projects/ParentSymGit/.git");
         [$parentSymGitOk, $parentSymGitOut] = $Capture(static fn (): bool => $Project->boot(['ParentSymGit/Child']));
         yield assert(
            assertion: $symGitOk === false && str_contains($symGitOut, 'symbolic link at .git')
               && $parentSymGitOk === false && str_contains($parentSymGitOut, 'symbolic link at .git')
               && file_exists("{$gitTarget}/HEAD") === false
               && file_exists("{$kit}/projects/SymGit/.agents") === false
               && file_exists("{$kit}/projects/SymGit/AGENTS.md") === false
               && file_exists("{$kit}/projects/ParentSymGit/Child/.agents") === false,
            description: 'a symlinked .git at the project or an ancestor project is refused before equipping or running git init, got: '
               . json_encode([$symGitOut, $parentSymGitOut])
         );

         // # 19. C14 — Non-dangling symlinks at `projects/Bootgly.projects.php` or `scripts/`
         //       are refused by `kit boot` (matching `validate()`, no deadlock)
         $realReg = "{$base}/real-reg.php";
         file_put_contents($realReg, "<?php\nreturn [];\n");
         $symRegKit = "{$base}/sym-reg-kit";
         mkdir("{$symRegKit}/projects", 0775, true);
         symlink($realReg, "{$symRegKit}/projects/Bootgly.projects.php");
         [$symRegBoot, $symRegOut] = $Capture(static fn (): bool => $BindKit($symRegKit)->run(['boot'], ['resources' => true]));
         $symRegValid = $BindKit($symRegKit)->validate();

         $realScripts = "{$base}/real-scripts";
         mkdir($realScripts, 0775, true);
         $symScriptsKit = "{$base}/sym-scripts-kit";
         mkdir($symScriptsKit, 0775, true);
         symlink($realScripts, "{$symScriptsKit}/scripts");
         [$symScriptsBoot, $symScriptsOut] = $Capture(static fn (): bool => $BindKit($symScriptsKit)->run(['boot'], ['resources' => true]));
         $symScriptsValid = $BindKit($symScriptsKit)->validate();
         yield assert(
            assertion: $symRegBoot === false && str_contains($symRegOut, 'A link holds projects/Bootgly.projects.php')
               && $symRegValid === false
               && $symScriptsBoot === false && str_contains($symScriptsOut, 'A link holds scripts/')
               && $symScriptsValid === false,
            description: 'non-dangling symlinks at projects/Bootgly.projects.php or scripts/ fail `kit boot` cleanly instead of deadlocking validate(), got: '
               . json_encode([$symRegOut, $symScriptsOut])
         );

         // # 20. T2 — Repeated `project Imported boot` idempotency on `.git/info/exclude`,
         //       `parse()` legacy `return array(...)` + double-quoted keys, and update-path `equip()` rollback
         [$reBootOk] = $Capture(static fn (): bool => $Project->boot(['Imported']));
         $excludeText = (string) file_get_contents("{$kit}/projects/Imported/.git/info/exclude");
         yield assert(
            assertion: $reBootOk === true && substr_count($excludeText, '/.agents/') === 1,
            description: 'repeating `project Imported boot` is idempotent and does not duplicate rules in .git/info/exclude'
         );

         file_put_contents("{$kit}/projects/Bootgly.projects.php", "<?php\nreturn array(\"Shop\" => array('interfaces' => array('CLI')));\n");
         file_put_contents("{$templates}/Bootgly/commands/templates/projects/.agents/rules/Alpha.md", "# Alpha\n\n- **MUST** — alpha v5.\n");
         [$arrayOk] = $Capture(static fn (): bool => $Kit->run(['boot'], ['agents' => true]));
         yield assert(
            assertion: $arrayOk === true
               && file_get_contents("{$kit}/projects/Shop/.agents/rules/Alpha.md") === "# Alpha\n\n- **MUST** — alpha v5.\n",
            description: '`parse()` handles legacy `return array(...)` syntax and double-quoted project keys'
         );

         if (function_exists('posix_geteuid') === false || posix_geteuid() !== 0) {
            file_put_contents("{$kit}/projects/Shop/.agents/rules/Alpha.md", "before-rollback\n");
            file_put_contents("{$kit}/projects/Shop/.agents/skills/bootgly-alpha/SKILL.md", $Skill('bootgly-alpha', 'Before.'));
            chmod("{$kit}/projects/Shop/.agents/skills", 0555);
            try {
               $rolledBack = $Kit->equip("{$kit}/projects/Shop");
            }
            finally {
               chmod("{$kit}/projects/Shop/.agents/skills", 0775);
            }
            yield assert(
               assertion: $rolledBack === false
                  && file_get_contents("{$kit}/projects/Shop/.agents/rules/Alpha.md") === "before-rollback\n",
               description: 'an update-path equip() failure rolls back already-swapped rules inside the project mirror'
            );
         }
      }
      finally {
         foreach ($environment as $key => $value) {
            if ($value === false) {
               putenv($key);
            }
            else {
               putenv("{$key}={$value}");
            }
         }
      }
   }
);
